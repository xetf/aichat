<?php

require_once __DIR__ . '/ChatProviderEndpointResolver.php';

class ChatAIClient {
    private array $provider;

    public function __construct(array $provider) {
        $this->provider = $provider;
    }

    public function streamMessages(array $messages, callable $onDelta, array $options = []): array {
        try {
            if (trim((string)($this->provider['api_key'] ?? '')) === '') {
                return $this->error('API 密钥未配置，请先在后台聊天配置中设置 API Key');
            }

            $normalizedMessages = $this->normalizeMessages($messages);
            if (empty($normalizedMessages)) {
                return $this->error('聊天消息不能为空');
            }

            set_time_limit(AppConfig::int('API_TIMEOUT_SECONDS', 300) + 30);

            $provider = $this->provider;
            $callPurpose = trim((string)($options['call_purpose'] ?? ''));
            $providerEffort = isset($provider['reasoning_effort']) ? trim((string)$provider['reasoning_effort']) : '';
            $reasoningEnabled = !empty($options['reasoning_enabled']);
            $onThinking = isset($options['on_thinking']) && is_callable($options['on_thinking']) ? $options['on_thinking'] : null;
            $onRequestMetadata = isset($options['on_request_metadata']) && is_callable($options['on_request_metadata']) ? $options['on_request_metadata'] : null;
            $onKeepalive = isset($options['on_keepalive']) && is_callable($options['on_keepalive']) ? $options['on_keepalive'] : null;
            $shouldStop = isset($options['should_stop']) && is_callable($options['should_stop']) ? $options['should_stop'] : null;
            $diagnosticsEnabled = class_exists('ChatStreamDiagnostics')
                && (!empty($options['diagnostics_enabled']) || ChatStreamDiagnostics::enabled($provider));
            $diagnosticsTurnId = $diagnosticsEnabled
                ? trim((string)($options['diagnostics_turn_id'] ?? ('stream-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)))))
                : '';
            $diagnosticsContext = isset($options['diagnostics_context']) && is_array($options['diagnostics_context'])
                ? $options['diagnostics_context']
                : [];
            $debugModelFilter = trim(AppConfig::get('CHAT_AI_STREAM_DEBUG_MODEL', ''));
            $debugStream = AppConfig::bool('CHAT_AI_STREAM_DEBUG', false)
                && ($debugModelFilter === '' || stripos((string)($provider['model'] ?? ''), $debugModelFilter) !== false);
            $debugLimit = max(1, min(30, AppConfig::int('CHAT_AI_STREAM_DEBUG_LIMIT', 8)));
            $keepaliveInterval = max(2, min(60, AppConfig::int('CHAT_STREAM_HEARTBEAT_SECONDS', 8)));
            $usesResponsesApi = $this->usesResponsesApi($provider);

            // 优先级：base 字段 < provider.extra_params < options.extra_request_params < stream
            // options.extra_request_params 用于画图等场景按调用方传入 size/n/quality 等扩展字段
            $extraRequestParams = isset($options['extra_request_params']) && is_array($options['extra_request_params'])
                ? $options['extra_request_params']
                : [];
            if ($usesResponsesApi) {
                $responsesInput = $this->buildResponsesInput($normalizedMessages);
                $providerExtraParams = $this->normalizeResponsesParams($provider['extra_params'] ?? []);
                $extraRequestParams = $this->normalizeResponsesParams($extraRequestParams);
                $baseRequest = [
                    'model' => $provider['model'],
                    'input' => $responsesInput['input'],
                    'instructions' => $this->responsesInstructions($responsesInput['instructions']),
                ];
                $requestBody = array_merge($baseRequest, $providerExtraParams, $extraRequestParams, [
                    'stream' => true,
                ]);
            } else {
                $requestBody = array_merge([
                    'model' => $provider['model'],
                    'messages' => $normalizedMessages,
                ], $provider['extra_params'] ?? [], $extraRequestParams, [
                    'stream' => true,
                ]);
            }
            $this->applyReasoningConfig($requestBody, $reasoningEnabled, $providerEffort, $usesResponsesApi, $provider);
            $outboundRequestSummary = $this->summarizeOutboundRequest($requestBody, $usesResponsesApi, $callPurpose);
            $effectiveUrl = $this->resolveRequestUrl($provider);
            if ($diagnosticsEnabled) {
                ChatStreamDiagnostics::log($diagnosticsTurnId, 'request', array_merge($diagnosticsContext, [
                    'provider_type' => (string)($provider['provider_type'] ?? ''),
                    'model' => (string)($provider['model'] ?? ''),
                    'base_url_host' => parse_url($effectiveUrl, PHP_URL_HOST) ?: '',
                    'reasoning_enabled' => $reasoningEnabled,
                    'provider_reasoning_effort' => $providerEffort,
                    'request' => $outboundRequestSummary,
                    'request_messages' => $this->summarizeRequestMessages($requestBody),
                ]));
            }
            if ($onRequestMetadata) {
                try {
                    $onRequestMetadata($outboundRequestSummary);
                } catch (Throwable $ignored) {
                }
            }

            $jsonData = json_encode($requestBody, JSON_UNESCAPED_UNICODE);
            if ($jsonData === false) {
                return $this->error('请求体 JSON 编码失败');
            }

            $ch = curl_init($effectiveUrl);
            if ($ch === false) {
                return $this->error('cURL 初始化失败，请检查 PHP 是否启用 curl 扩展');
            }

            $sslVerify = AppConfig::bool('SSL_VERIFY', true);
            $extraHeaders = [];
            foreach (($provider['extra_headers'] ?? []) as $key => $value) {
                if ((string)$value !== '') {
                    $extraHeaders[] = $key . ': ' . $value;
                }
            }

            $headers = array_merge([
                'Authorization: Bearer ' . $provider['api_key'],
                'Content-Type: application/json',
                'Accept: text/event-stream',
            ], $extraHeaders);

            $buffer = '';
            $fullContent = '';
            $fullReasoning = '';
            $snapshotMode = null; // null=未知, true=snapshot(全量), false=delta(增量), 同一次请求内锁定
            $streamError = null;
            $stopped = false;
            $rawResponse = '';
            $debugSamples = [];
            $debugStats = [
                'events' => 0,
                'reasoning_events' => 0,
                'content_events' => 0,
            ];
            $diagnosticsSeq = 0;
            $diagnosticsChunkSeq = 0;
            $lastKeepaliveAt = microtime(true);
            $sendKeepalive = function () use ($onKeepalive, $keepaliveInterval, &$lastKeepaliveAt): void {
                if (!$onKeepalive) {
                    return;
                }
                $now = microtime(true);
                if ($now - $lastKeepaliveAt < $keepaliveInterval) {
                    return;
                }
                $lastKeepaliveAt = $now;
                try {
                    $onKeepalive();
                } catch (Throwable $ignored) {
                }
            };

            $writeFn = function ($ch, string $chunk) use (&$buffer, &$fullContent, &$fullReasoning, &$snapshotMode, &$streamError, &$stopped, &$rawResponse, &$debugSamples, &$debugStats, &$diagnosticsSeq, &$diagnosticsChunkSeq, $debugStream, $debugLimit, $diagnosticsEnabled, $diagnosticsTurnId, $onDelta, $onThinking, $shouldStop, $sendKeepalive): int {
                $sendKeepalive();
                if ($shouldStop && $shouldStop()) {
                    $stopped = true;
                    return 0;
                }

                if ($diagnosticsEnabled) {
                    $diagnosticsChunkSeq++;
                    ChatStreamDiagnostics::log($diagnosticsTurnId, 'raw_chunk', [
                        'chunk_seq' => $diagnosticsChunkSeq,
                        'summary' => ChatStreamDiagnostics::textSummary($chunk),
                    ]);
                }

                if (strlen($rawResponse) < 4000) {
                    $rawResponse .= substr($chunk, 0, 4000 - strlen($rawResponse));
                }

                $buffer .= str_replace("\r\n", "\n", $chunk);
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);

                    if ($line === '' || substr($line, 0, 5) !== 'data:') {
                        continue;
                    }

                    $payload = trim(substr($line, 5));
                    if ($payload === '' || $payload === '[DONE]') {
                        if ($diagnosticsEnabled && $payload === '[DONE]') {
                            ChatStreamDiagnostics::log($diagnosticsTurnId, 'raw_event', [
                                'seq' => ++$diagnosticsSeq,
                                'done' => true,
                            ]);
                        }
                        continue;
                    }

                    $seq = ++$diagnosticsSeq;
                    if ($diagnosticsEnabled) {
                        ChatStreamDiagnostics::log($diagnosticsTurnId, 'raw_event', [
                            'seq' => $seq,
                            'summary' => ChatStreamDiagnostics::textSummary($payload),
                        ]);
                    }

                    $data = json_decode($payload, true);
                    if (!is_array($data)) {
                        if ($diagnosticsEnabled) {
                            ChatStreamDiagnostics::log($diagnosticsTurnId, 'parse_error', [
                                'seq' => $seq,
                                'json_error' => json_last_error_msg(),
                                'payload' => ChatStreamDiagnostics::textSummary($payload, 4000),
                            ]);
                        }
                        continue;
                    }

                    if (isset($data['error'])) {
                        $providerMessage = $data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE);
                        if ($diagnosticsEnabled) {
                            ChatStreamDiagnostics::log($diagnosticsTurnId, 'provider_error', [
                                'seq' => $seq,
                                'error' => $data['error'],
                            ]);
                        }
                        $streamError = 'AI API 错误: ' . $providerMessage;
                        return 0;
                    }

                    // 新增：记录原始 reasoning 字段（用于定位重复根因）
                    if ($debugStream) {
                        $rawReasoningPaths = [];
                        $choice = $data['choices'][0] ?? null;
                        if (is_array($choice)) {
                            $deltaNode = $choice['delta'] ?? null;
                            if (is_array($deltaNode)) {
                                // 检查所有可能的 reasoning 字段名
                                foreach (['reasoning_content', 'reasoning', 'reasoning_text', 'thinking'] as $field) {
                                    if (isset($deltaNode[$field]) && $deltaNode[$field] !== '') {
                                        $rawReasoningPaths[] = ['path' => 'choices[0].delta.' . $field, 'content' => (string)$deltaNode[$field]];
                                    }
                                }
                                // 检查 reasoning_details 数组（OpenRouter kimi-k2.6 使用此格式）
                                if (isset($deltaNode['reasoning_details']) && is_array($deltaNode['reasoning_details'])) {
                                    foreach ($deltaNode['reasoning_details'] as $ri => $rd) {
                                        if (is_array($rd) && isset($rd['content']) && $rd['content'] !== '') {
                                            $rawReasoningPaths[] = [
                                                'path' => "choices[0].delta.reasoning_details[$ri].content",
                                                'content' => (string)$rd['content'],
                                                'type' => isset($rd['type']) ? (string)$rd['type'] : '',
                                            ];
                                        }
                                        // 也检查 reasoning_details 中的 text 字段
                                        foreach (['text', 'value', 'delta', 'summary'] as $rf) {
                                            if (isset($rd[$rf]) && $rd[$rf] !== '') {
                                                $rawReasoningPaths[] = [
                                                    'path' => "choices[0].delta.reasoning_details[$ri].$rf",
                                                    'content' => (string)$rd[$rf],
                                                ];
                                            }
                                        }
                                    }
                                }
                            }
                        }
                        // 也检查顶层 delta
                        if (isset($data['delta']) && is_array($data['delta'])) {
                            foreach (['reasoning_content', 'reasoning', 'thinking'] as $field) {
                                if (isset($data['delta'][$field]) && $data['delta'][$field] !== '') {
                                    $rawReasoningPaths[] = ['path' => 'delta.' . $field, 'content' => (string)$data['delta'][$field]];
                                }
                            }
                        }
                        foreach ($rawReasoningPaths as $rr) {
                            $debugSamples[] = [
                                '_RAW_REASONING' => true,
                                'raw_path' => $rr['path'],
                                'raw_type' => $rr['type'] ?? '',
                                'raw_content' => $rr['content'],
                                'raw_length' => strlen($rr['content']),
                                'raw_mb_length' => mb_strlen($rr['content'], 'UTF-8'),
                                'raw_hex_preview' => strlen(bin2hex($rr['content'])) > 120 ? substr(bin2hex($rr['content']), 0, 120) . '...' : bin2hex($rr['content']),
                            ];
                        }
                    }

                    $thinkingDelta = $this->extractThinkingDelta($data);
                    $delta = $this->extractContentDelta($data);
                    if ($delta === '' && $fullContent === '' && $this->isCompletedResponseEvent($data)) {
                        $delta = $this->extractFinalContent($data);
                    }
                    if ($thinkingDelta === '' && $fullReasoning === '' && $this->isCompletedResponseEvent($data)) {
                        $thinkingDelta = $this->extractFinalReasoning($data);
                    }

                    if ($debugStream) {
                        $debugStats['events']++;
                        if ($thinkingDelta !== '') {
                            $debugStats['reasoning_events']++;
                        }
                        if ($delta !== '') {
                            $debugStats['content_events']++;
                        }
                        $hasReasoningSignals = $this->payloadHasReasoningSignals($data);
                        if (count($debugSamples) < $debugLimit || ($hasReasoningSignals && count($debugSamples) < $debugLimit + 10)) {
                            $debugSamples[] = $this->summarizeStreamPayload($data, (string)$thinkingDelta, (string)$delta);
                        }
                    }
                    if ($diagnosticsEnabled) {
                        ChatStreamDiagnostics::log($diagnosticsTurnId, 'parsed_event', [
                            'seq' => $seq,
                            'summary' => $this->summarizeStreamPayload($data, (string)$thinkingDelta, (string)$delta),
                            'tool_like_paths' => $this->findToolLikePaths($data),
                            'on_thinking_enabled' => $onThinking !== null,
                            'thinking_delta' => $thinkingDelta !== '' ? ChatStreamDiagnostics::textSummary((string)$thinkingDelta, 4000) : null,
                            'content_delta' => $delta !== '' ? ChatStreamDiagnostics::textSummary((string)$delta, 4000) : null,
                        ]);
                    }

                    if ($thinkingDelta !== '') {
                        // 防御性去重：AABB 重复模式检测
                        // 根因已通过 appendReasoningCandidates 优先级策略修复
                        // （reasoning_details 与 reasoning 不再重复提取）
                        // 此处保留作为额外安全网，应对可能的其他重复场景
                        $thinkingDelta = $this->deduplicateThinkingDelta($thinkingDelta);

                        if ($thinkingDelta !== '') {
                            // 快照/增量模式自适应（模式在同一次流式请求中锁定）
                            if ($fullReasoning === '') {
                                // 首个chunk：直接追加，不锁定模式
                                $fullReasoning = $thinkingDelta;
                                if ($onThinking) {
                                    if ($diagnosticsEnabled) {
                                        ChatStreamDiagnostics::log($diagnosticsTurnId, 'callback_thinking', [
                                            'seq' => $seq,
                                            'mode' => 'first',
                                            'delta' => ChatStreamDiagnostics::textSummary($thinkingDelta, 4000),
                                            'reasoning_total_chars' => ChatStreamDiagnostics::textLength($fullReasoning),
                                        ]);
                                    }
                                    $onThinking($thinkingDelta);
                                }
                            } else {
                                // 第二个及后续chunk：先锁定模式，再按模式处理
                                if ($snapshotMode === null) {
                                    $currLen = strlen($thinkingDelta);
                                    $prevLen = strlen($fullReasoning);
                                    $snapshotMode = ($currLen > $prevLen && strncmp($thinkingDelta, $fullReasoning, $prevLen) === 0);
                                }

                                if ($snapshotMode) {
                                    // Snapshot（全量）模式
                                    $currLen = strlen($thinkingDelta);
                                    $prevLen = strlen($fullReasoning);
                                    if ($currLen > $prevLen) {
                                        $realDelta = substr($thinkingDelta, $prevLen);
                                        if ($diagnosticsEnabled && $onThinking) {
                                            ChatStreamDiagnostics::log($diagnosticsTurnId, 'callback_thinking', [
                                                'seq' => $seq,
                                                'mode' => 'snapshot_delta',
                                                'delta' => ChatStreamDiagnostics::textSummary($realDelta, 4000),
                                                'reasoning_total_chars' => ChatStreamDiagnostics::textLength($thinkingDelta),
                                            ]);
                                        }
                                        $fullReasoning = $thinkingDelta; // 替换为全量
                                        if ($onThinking) {
                                            $onThinking($realDelta); // 只推送真实增量
                                        }
                                    }
                                    // 异常chunk（长度不增反减）：静默丢弃，保护现有内容
                                } else {
                                    // Delta（增量）模式：标准追加
                                    $fullReasoning .= $thinkingDelta;
                                    if ($diagnosticsEnabled && $onThinking) {
                                        ChatStreamDiagnostics::log($diagnosticsTurnId, 'callback_thinking', [
                                            'seq' => $seq,
                                            'mode' => 'delta',
                                            'delta' => ChatStreamDiagnostics::textSummary($thinkingDelta, 4000),
                                            'reasoning_total_chars' => ChatStreamDiagnostics::textLength($fullReasoning),
                                        ]);
                                    }
                                    if ($onThinking) {
                                        $onThinking($thinkingDelta);
                                    }
                                }
                            }
                        }
                    }

                    if ($delta !== '') {
                        $fullContent .= (string)$delta;
                        if ($diagnosticsEnabled) {
                            ChatStreamDiagnostics::log($diagnosticsTurnId, 'callback_delta', [
                                'seq' => $seq,
                                'delta' => ChatStreamDiagnostics::textSummary((string)$delta, 4000),
                                'content_total_chars' => ChatStreamDiagnostics::textLength($fullContent),
                            ]);
                        }
                        $onDelta((string)$delta);
                        if ($shouldStop && $shouldStop()) {
                            $stopped = true;
                            return 0;
                        }
                    }
                }

                return strlen($chunk);
            };

            $progressFn = function (...$args) use (&$stopped, $shouldStop, $sendKeepalive): int {
                $sendKeepalive();
                if ($shouldStop && $shouldStop()) {
                    $stopped = true;
                    return 1;
                }
                return 0;
            };

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $jsonData,
                CURLOPT_TIMEOUT => AppConfig::int('API_TIMEOUT_SECONDS', 300),
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => $sslVerify,
                CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_WRITEFUNCTION => $writeFn,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => $progressFn,
            ]);

            $ok = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);

            if ($debugStream) {
                $this->logStreamDebug($provider, $requestBody, $reasoningEnabled, $providerEffort, (int)$httpCode, (int)$curlErrno, (string)$curlError, $fullContent, $fullReasoning, $debugStats, $debugSamples, $effectiveUrl);
            }
            if ($diagnosticsEnabled) {
                ChatStreamDiagnostics::log($diagnosticsTurnId, 'curl_done', [
                    'http_code' => (int)$httpCode,
                    'curl_errno' => (int)$curlErrno,
                    'curl_error' => (string)$curlError,
                    'content_chars' => ChatStreamDiagnostics::textLength($fullContent),
                    'reasoning_chars' => ChatStreamDiagnostics::textLength($fullReasoning),
                    'stopped' => $stopped,
                    'stream_error' => $streamError,
                    'stats' => $debugStats,
                    'effective_url_host' => $effectiveUrl !== '' ? (parse_url($effectiveUrl, PHP_URL_HOST) ?: '') : '',
                    'effective_url_path' => $effectiveUrl !== '' ? (parse_url($effectiveUrl, PHP_URL_PATH) ?: '') : '',
                ]);
            }

            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }

            if ($streamError !== null) {
                return $this->error($streamError);
            }

            if ($stopped) {
                return [
                    'status' => 'stopped',
                    'data' => $fullContent,
                    'reasoning' => $fullReasoning,
                    'provider' => [
                        'provider_type' => $provider['provider_type'] ?? '',
                        'model' => $provider['model'] ?? '',
                    ],
                ];
            }

            if ($curlError || $ok === false) {
                $errorMessage = $curlError ?: ('cURL 执行失败 (errno=' . $curlErrno . ')');
                return $this->error('网络连接失败：' . $errorMessage);
            }

            if ($httpCode === 401) {
                return $this->error('API 密钥无效或已过期，请检查 AI 提供商配置');
            }
            if ($httpCode === 429) {
                return $this->error('请求过于频繁，请稍后再试（API 限流）');
            }
            if ($httpCode === 400) {
                return $this->error('API 参数错误: ' . $this->safeSubstr($rawResponse, 0, 500));
            }
            if ($httpCode !== 200) {
                return $this->error('API 请求失败 (HTTP ' . $httpCode . ')：' . $this->safeSubstr($rawResponse, 0, 500));
            }
            if ($fullContent === '') {
                return $this->error($fullReasoning !== '' ? '模型返回了推理内容但没有正式回复，请尝试关闭深度思考。' : 'API 流式响应为空');
            }

            return [
                'status' => 'success',
                'data' => $fullContent,
                'reasoning' => $fullReasoning,
                'provider' => [
                    'provider_type' => $provider['provider_type'] ?? '',
                    'model' => $provider['model'] ?? '',
                ],
            ];
        } catch (Throwable $e) {
            return $this->error('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    public function completeMessages(array $messages, array $options = []): array {
        try {
            if (trim((string)($this->provider['api_key'] ?? '')) === '') {
                return $this->error('API 密钥未配置，请先在后台聊天配置中设置 API Key');
            }

            $normalizedMessages = $this->normalizeMessages($messages);
            if (empty($normalizedMessages)) {
                return $this->error('聊天消息不能为空');
            }

            $provider = $this->provider;
            $callPurpose = trim((string)($options['call_purpose'] ?? ''));
            unset($options['call_purpose']);
            $onRequestMetadata = isset($options['on_request_metadata']) && is_callable($options['on_request_metadata']) ? $options['on_request_metadata'] : null;
            unset($options['on_request_metadata']);
            // 把 timeout_seconds 从 options 抽出来，避免被 array_merge 进 request body
            $timeoutOverride = isset($options['timeout_seconds']) ? max(15, min(1800, (int)$options['timeout_seconds'])) : 0;
            unset($options['timeout_seconds']);
            $disableReasoning = !empty($options['disable_reasoning']);
            unset($options['disable_reasoning']);
            $usesResponsesApi = $this->usesResponsesApi($provider);
            if ($usesResponsesApi) {
                $responsesInput = $this->buildResponsesInput($normalizedMessages);
                $providerExtraParams = $this->normalizeResponsesParams($provider['extra_params'] ?? []);
                $options = $this->normalizeResponsesParams($options);
                if ($disableReasoning) {
                    $providerExtraParams = $this->withoutReasoningParams($providerExtraParams);
                    $options = $this->withoutReasoningParams($options);
                }
                $baseRequest = [
                    'model' => $provider['model'],
                    'input' => $responsesInput['input'],
                    'instructions' => $this->responsesInstructions($responsesInput['instructions']),
                ];
                $requestBody = array_merge($baseRequest, $providerExtraParams, $options, [
                    'stream' => false,
                ]);
            } else {
                $providerExtraParams = $provider['extra_params'] ?? [];
                if ($disableReasoning) {
                    $providerExtraParams = $this->withoutReasoningParams($providerExtraParams);
                    $options = $this->withoutReasoningParams($options);
                }
                $requestBody = array_merge([
                    'model' => $provider['model'],
                    'messages' => $normalizedMessages,
                ], $providerExtraParams, $options, [
                    'stream' => false,
                ]);
            }
            $this->normalizeOpenRouterLegacyReasoning($requestBody, $provider);

            $jsonData = json_encode($requestBody, JSON_UNESCAPED_UNICODE);
            if ($jsonData === false) {
                return $this->error('请求体 JSON 编码失败');
            }

            if ($onRequestMetadata) {
                try {
                    $onRequestMetadata($this->summarizeOutboundRequest($requestBody, $usesResponsesApi, $callPurpose));
                } catch (Throwable $ignored) {
                }
            }

            $effectiveUrl = $this->resolveRequestUrl($provider);
            $ch = curl_init($effectiveUrl);
            if ($ch === false) {
                return $this->error('cURL 初始化失败，请检查 PHP 是否启用 curl 扩展');
            }

            $extraHeaders = [];
            foreach (($provider['extra_headers'] ?? []) as $key => $value) {
                if ((string)$value !== '') {
                    $extraHeaders[] = $key . ': ' . $value;
                }
            }
            $sslVerify = AppConfig::bool('SSL_VERIFY', true);

            // 默认 120s 走快路径；调用方显式给 timeout_seconds 时优先（最长 30 分钟）。
            // 关键：调长 PHP 的 set_time_limit 防止 PHP 自己先 504。
            $effectiveTimeout = $timeoutOverride > 0
                ? $timeoutOverride
                : min(AppConfig::int('API_TIMEOUT_SECONDS', 300), 120);
            @set_time_limit($effectiveTimeout + 30);

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $jsonData,
                CURLOPT_TIMEOUT => $effectiveTimeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER => array_merge([
                    'Authorization: Bearer ' . $provider['api_key'],
                    'Content-Type: application/json',
                    'Accept: application/json',
                ], $extraHeaders),
                CURLOPT_SSL_VERIFYPEER => $sslVerify,
                CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }

            if ($curlError || $response === false) {
                return $this->error('网络连接失败：' . ($curlError ?: 'cURL 执行失败'));
            }
            if ($httpCode < 200 || $httpCode >= 300) {
                return $this->error('API 请求失败 (HTTP ' . $httpCode . ')：' . $this->safeSubstr((string)$response, 0, 500));
            }

            $data = json_decode((string)$response, true);
            if (!is_array($data)) {
                return $this->error('API 返回 JSON 解析失败');
            }
            if (isset($data['error'])) {
                $providerMessage = $data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE);
                return $this->error('AI API 错误: ' . $providerMessage);
            }

            $content = $this->extractFinalContent($data);
            $content = trim((string)$content);
            if ($content === '') {
                return $this->error('API 响应内容为空' . $this->emptyContentSuffix($data));
            }

            return [
                'status' => 'success',
                'data' => $content,
                'provider' => [
                    'provider_type' => $provider['provider_type'] ?? '',
                    'model' => $provider['model'] ?? '',
                ],
            ];
        } catch (Throwable $e) {
            return $this->error('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    public function completeMessagesWithTools(array $messages, array $tools, array $options = []): array {
        try {
            if (trim((string)($this->provider['api_key'] ?? '')) === '') {
                return $this->error('API key is not configured');
            }
            if (empty($tools)) {
                return $this->completeMessages($messages, $options);
            }

            $normalizedMessages = $this->normalizeMessages($messages);
            if (empty($normalizedMessages)) {
                return $this->error('messages cannot be empty');
            }

            $provider = $this->provider;
            $timeoutOverride = isset($options['timeout_seconds']) ? max(5, min(1800, (int)$options['timeout_seconds'])) : 0;
            $callPurpose = trim((string)($options['call_purpose'] ?? ''));
            unset($options['timeout_seconds'], $options['call_purpose']);
            $disableReasoning = !empty($options['disable_reasoning']);
            unset($options['disable_reasoning']);
            $reasoningEnabled = !empty($options['reasoning_enabled']) && !$disableReasoning;
            unset($options['reasoning_enabled']);
            $toolChoice = $options['tool_choice'] ?? 'auto';
            unset($options['tool_choice']);
            $responsesPreviousId = trim((string)($options['responses_previous_response_id'] ?? ''));
            unset($options['responses_previous_response_id']);
            $responsesInput = is_array($options['responses_input'] ?? null) ? $options['responses_input'] : [];
            unset($options['responses_input']);
            unset($options['on_delta'], $options['on_thinking'], $options['on_keepalive'], $options['should_stop'], $options['on_request_metadata']);

            $usesResponsesApi = $this->usesResponsesApi($provider);
            $toolDefinitions = ChatToolSchemaValidator::toolDefinitions($tools, $usesResponsesApi);
            if ($usesResponsesApi) {
                $providerExtraParams = $this->normalizeResponsesParams($provider['extra_params'] ?? []);
                $options = $this->normalizeResponsesParams($options);
                if ($disableReasoning) {
                    $providerExtraParams = $this->withoutReasoningParams($providerExtraParams);
                    $options = $this->withoutReasoningParams($options);
                }
                if ($responsesPreviousId !== '' && !empty($responsesInput)) {
                    $baseRequest = [
                        'model' => $provider['model'],
                        'previous_response_id' => $responsesPreviousId,
                        'input' => $responsesInput,
                    ];
                } else {
                    $responses = $this->buildResponsesInput($normalizedMessages);
                    $baseRequest = [
                        'model' => $provider['model'],
                        'input' => $responses['input'],
                        'instructions' => $this->responsesInstructions($responses['instructions']),
                    ];
                }
                $requestBody = array_merge($baseRequest, $providerExtraParams, $options, [
                    'stream' => false,
                    'tools' => $toolDefinitions,
                    'tool_choice' => $toolChoice,
                ]);
            } else {
                $providerExtraParams = $provider['extra_params'] ?? [];
                if ($disableReasoning) {
                    $providerExtraParams = $this->withoutReasoningParams($providerExtraParams);
                    $options = $this->withoutReasoningParams($options);
                }
                $requestBody = array_merge([
                    'model' => $provider['model'],
                    'messages' => $normalizedMessages,
                    'tools' => $toolDefinitions,
                    'tool_choice' => $toolChoice,
                ], $providerExtraParams, $options, [
                    'stream' => false,
                ]);
            }
            if (!$disableReasoning) {
                $providerEffort = isset($provider['reasoning_effort']) ? trim((string)$provider['reasoning_effort']) : '';
                $this->applyReasoningConfig($requestBody, $reasoningEnabled, $providerEffort, $usesResponsesApi, $provider);
            }
            $this->normalizeOpenRouterLegacyReasoning($requestBody, $provider);
            $outboundRequestSummary = $this->summarizeOutboundRequest($requestBody, $usesResponsesApi, $callPurpose);

            $jsonData = json_encode($requestBody, JSON_UNESCAPED_UNICODE);
            if ($jsonData === false) {
                return $this->error('request JSON encode failed');
            }

            $effectiveTimeout = $timeoutOverride > 0
                ? $timeoutOverride
                : min(AppConfig::int('API_TIMEOUT_SECONDS', 300), 120);
            @set_time_limit($effectiveTimeout + 30);

            $extraHeaders = [];
            foreach (($provider['extra_headers'] ?? []) as $key => $value) {
                if ((string)$value !== '') {
                    $extraHeaders[] = $key . ': ' . $value;
                }
            }
            $sslVerify = AppConfig::bool('SSL_VERIFY', true);
            $requestUrl = $this->resolveRequestUrl($provider);
            $this->agentToolLog('CHAT_AGENT_HTTP_REQUEST', [
                'call_purpose' => $callPurpose,
                'provider_type' => (string)($provider['provider_type'] ?? ''),
                'model' => (string)($provider['model'] ?? ''),
                'base_url_host' => (string)(parse_url($requestUrl, PHP_URL_HOST) ?: ''),
                'request_url_host' => (string)(parse_url($requestUrl, PHP_URL_HOST) ?: ''),
                'uses_responses_api' => $usesResponsesApi,
                'timeout_seconds' => $effectiveTimeout,
                'tools_count' => count($toolDefinitions),
                'tool_choice' => $toolChoice,
                'message_count' => count($normalizedMessages),
                'has_previous_response_id' => $responsesPreviousId !== '',
                'responses_input_count' => count($responsesInput),
                'request_keys' => array_keys($requestBody),
                'reasoning_enabled' => !$disableReasoning && !empty($outboundRequestSummary['has_any_reasoning_signal']),
                'outbound_request' => $outboundRequestSummary,
            ]);
            $requestStarted = microtime(true);
            $ch = curl_init($requestUrl);
            if ($ch === false) {
                $this->agentToolLog('CHAT_AGENT_HTTP_FAILED', [
                    'call_purpose' => $callPurpose,
                    'provider_type' => (string)($provider['provider_type'] ?? ''),
                    'model' => (string)($provider['model'] ?? ''),
                    'message' => 'curl init failed',
                ], 'warning');
                return $this->error('curl init failed');
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $jsonData,
                CURLOPT_TIMEOUT => $effectiveTimeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER => array_merge([
                    'Authorization: Bearer ' . $provider['api_key'],
                    'Content-Type: application/json',
                    'Accept: application/json',
                ], $extraHeaders),
                CURLOPT_SSL_VERIFYPEER => $sslVerify,
                CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);
            curl_close($ch);
            $durationMs = (int)round((microtime(true) - $requestStarted) * 1000);
            if ($curlError || $response === false) {
                $this->agentToolLog('CHAT_AGENT_HTTP_FAILED', [
                    'call_purpose' => $callPurpose,
                    'provider_type' => (string)($provider['provider_type'] ?? ''),
                    'model' => (string)($provider['model'] ?? ''),
                    'http_code' => (int)$httpCode,
                    'curl_errno' => (int)$curlErrno,
                    'curl_error' => $curlError,
                    'duration_ms' => $durationMs,
                ], 'warning');
                return $this->error('network request failed: ' . ($curlError ?: 'curl failed'));
            }
            if ($httpCode < 200 || $httpCode >= 300) {
                $failureMessage = $this->agentToolFailureMessage(
                    (int)$httpCode,
                    $this->safeSubstr((string)$response, 0, 500),
                    $provider,
                    $usesResponsesApi
                );
                $this->agentToolLog('CHAT_AGENT_HTTP_FAILED', [
                    'call_purpose' => $callPurpose,
                    'provider_type' => (string)($provider['provider_type'] ?? ''),
                    'model' => (string)($provider['model'] ?? ''),
                    'http_code' => (int)$httpCode,
                    'curl_errno' => (int)$curlErrno,
                    'duration_ms' => $durationMs,
                    'classified_message' => $failureMessage,
                    'response_preview' => $this->safeSubstr((string)$response, 0, 500),
                ], 'warning');
                return $this->error($failureMessage);
            }

            $decodedResponse = $this->decodeJsonOrSseResponse((string)$response);
            $data = is_array($decodedResponse['data'] ?? null) ? $decodedResponse['data'] : [];
            if (($decodedResponse['status'] ?? '') !== 'ok' || !is_array($data)) {
                $this->agentToolLog('CHAT_AGENT_HTTP_FAILED', [
                    'call_purpose' => $callPurpose,
                    'provider_type' => (string)($provider['provider_type'] ?? ''),
                    'model' => (string)($provider['model'] ?? ''),
                    'http_code' => (int)$httpCode,
                    'duration_ms' => $durationMs,
                    'response_bytes' => strlen((string)$response),
                    'message' => 'response JSON parse failed',
                    'json_error' => (string)($decodedResponse['json_error'] ?? ''),
                    'looks_like_sse' => !empty($decodedResponse['looks_like_sse']),
                    'response_preview' => $this->safeSubstr((string)$response, 0, 300),
                ], 'warning');
                return $this->error('tool call response JSON parse failed');
            }
            if (isset($data['error'])) {
                $providerMessage = $data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE);
                $failureMessage = $this->agentToolFailureMessage(
                    (int)$httpCode,
                    (string)$providerMessage,
                    $provider,
                    $usesResponsesApi
                );
                $this->agentToolLog('CHAT_AGENT_HTTP_FAILED', [
                    'call_purpose' => $callPurpose,
                    'provider_type' => (string)($provider['provider_type'] ?? ''),
                    'model' => (string)($provider['model'] ?? ''),
                    'http_code' => (int)$httpCode,
                    'duration_ms' => $durationMs,
                    'classified_message' => $failureMessage,
                    'message' => (string)$providerMessage,
                ], 'warning');
                return $this->error($failureMessage);
            }

            $content = trim((string)$this->extractFinalContent($data));
            $reasoningContent = trim((string)$this->extractFinalReasoning($data));
            $toolCalls = $usesResponsesApi
                ? $this->extractResponsesToolCalls($data)
                : $this->extractChatCompletionToolCalls($data);

            $this->agentToolLog('CHAT_AGENT_HTTP_RESPONSE', [
                'call_purpose' => $callPurpose,
                'provider_type' => (string)($provider['provider_type'] ?? ''),
                'model' => (string)($provider['model'] ?? ''),
                'http_code' => (int)$httpCode,
                'duration_ms' => $durationMs,
                'response_bytes' => strlen((string)$response),
                'response_format' => (string)($decodedResponse['format'] ?? 'json'),
                'content_chars' => $this->textLength($content),
                'reasoning_chars' => $this->textLength($reasoningContent),
                'tool_calls_count' => count($toolCalls),
                'tool_names' => array_values(array_filter(array_map(static function ($call): string {
                    return is_array($call) ? (string)($call['name'] ?? '') : '';
                }, $toolCalls))),
                'responses_api' => $usesResponsesApi,
            ]);

            return [
                'status' => 'success',
                'data' => $content,
                'reasoning' => $reasoningContent,
                'tool_calls' => $toolCalls,
                'assistant_message' => $this->toolAssistantMessage($content, $toolCalls, $reasoningContent),
                'response_id' => trim((string)($data['id'] ?? ($data['response']['id'] ?? ''))),
                'responses_api' => $usesResponsesApi,
                'provider' => [
                    'provider_type' => $provider['provider_type'] ?? '',
                    'model' => $provider['model'] ?? '',
                ],
            ];
        } catch (Throwable $e) {
            $this->agentToolLog('CHAT_AGENT_HTTP_EXCEPTION', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], 'error');
            return $this->error('tool call failed: ' . $e->getMessage());
        }
    }

    public function streamMessagesWithTools(array $messages, array $tools, array $options = []): array {
        try {
            if (trim((string)($this->provider['api_key'] ?? '')) === '') {
                return $this->error('API key is not configured');
            }
            if (empty($tools)) {
                return ['status' => 'fallback', 'message' => 'no tools configured'];
            }

            $normalizedMessages = $this->normalizeMessages($messages);
            if (empty($normalizedMessages)) {
                return $this->error('messages cannot be empty');
            }

            $provider = $this->provider;
            if ($this->usesResponsesApi($provider) || !$this->usesChatCompletionsApi($provider)) {
                return ['status' => 'fallback', 'message' => 'streaming tool calls are only enabled for chat completions'];
            }

            $timeoutOverride = isset($options['timeout_seconds']) ? max(5, min(1800, (int)$options['timeout_seconds'])) : 0;
            $callPurpose = trim((string)($options['call_purpose'] ?? ''));
            $disableReasoning = !empty($options['disable_reasoning']);
            $reasoningEnabled = !empty($options['reasoning_enabled']) && !$disableReasoning;
            $toolChoice = $options['tool_choice'] ?? 'auto';
            $onDelta = isset($options['on_delta']) && is_callable($options['on_delta']) ? $options['on_delta'] : null;
            $onThinking = isset($options['on_thinking']) && is_callable($options['on_thinking']) ? $options['on_thinking'] : null;
            $onKeepalive = isset($options['on_keepalive']) && is_callable($options['on_keepalive']) ? $options['on_keepalive'] : null;
            $shouldStop = isset($options['should_stop']) && is_callable($options['should_stop']) ? $options['should_stop'] : null;
            $onRequestMetadata = isset($options['on_request_metadata']) && is_callable($options['on_request_metadata']) ? $options['on_request_metadata'] : null;
            unset(
                $options['timeout_seconds'],
                $options['call_purpose'],
                $options['disable_reasoning'],
                $options['reasoning_enabled'],
                $options['tool_choice'],
                $options['on_delta'],
                $options['on_thinking'],
                $options['on_keepalive'],
                $options['should_stop'],
                $options['on_request_metadata']
            );

            $providerExtraParams = $provider['extra_params'] ?? [];
            if ($disableReasoning) {
                $providerExtraParams = $this->withoutReasoningParams($providerExtraParams);
                $options = $this->withoutReasoningParams($options);
            }
            $toolDefinitions = ChatToolSchemaValidator::toolDefinitions($tools, false);
            $requestBody = array_merge([
                'model' => $provider['model'],
                'messages' => $normalizedMessages,
                'tools' => $toolDefinitions,
                'tool_choice' => $toolChoice,
            ], $providerExtraParams, $options, [
                'stream' => true,
            ]);
            if (!$disableReasoning) {
                $providerEffort = isset($provider['reasoning_effort']) ? trim((string)$provider['reasoning_effort']) : '';
                $this->applyReasoningConfig($requestBody, $reasoningEnabled, $providerEffort, false, $provider);
            }
            $this->normalizeOpenRouterLegacyReasoning($requestBody, $provider);
            $outboundRequestSummary = $this->summarizeOutboundRequest($requestBody, false, $callPurpose);

            $jsonData = json_encode($requestBody, JSON_UNESCAPED_UNICODE);
            if ($jsonData === false) {
                return $this->error('request JSON encode failed');
            }

            if ($onRequestMetadata) {
                try {
                    $onRequestMetadata($outboundRequestSummary);
                } catch (Throwable $ignored) {
                }
            }

            $effectiveTimeout = $timeoutOverride > 0
                ? $timeoutOverride
                : min(AppConfig::int('API_TIMEOUT_SECONDS', 300), 120);
            @set_time_limit($effectiveTimeout + 30);

            $extraHeaders = [];
            foreach (($provider['extra_headers'] ?? []) as $key => $value) {
                if ((string)$value !== '') {
                    $extraHeaders[] = $key . ': ' . $value;
                }
            }
            $sslVerify = AppConfig::bool('SSL_VERIFY', true);
            $requestUrl = $this->resolveRequestUrl($provider);
            $this->agentToolLog('CHAT_AGENT_STREAM_TOOL_REQUEST', [
                'call_purpose' => $callPurpose,
                'provider_type' => (string)($provider['provider_type'] ?? ''),
                'model' => (string)($provider['model'] ?? ''),
                'base_url_host' => (string)(parse_url($requestUrl, PHP_URL_HOST) ?: ''),
                'request_url_host' => (string)(parse_url($requestUrl, PHP_URL_HOST) ?: ''),
                'timeout_seconds' => $effectiveTimeout,
                'tools_count' => count($toolDefinitions),
                'tool_choice' => $toolChoice,
                'message_count' => count($normalizedMessages),
                'reasoning_enabled' => $reasoningEnabled,
                'outbound_request' => $outboundRequestSummary,
            ]);

            $ch = curl_init($requestUrl);
            if ($ch === false) {
                return $this->error('curl init failed');
            }

            $buffer = '';
            $rawResponse = '';
            $fullContent = '';
            $fullReasoning = '';
            $snapshotMode = null;
            $streamError = null;
            $stopped = false;
            $finishReason = '';
            $toolCallParts = [];
            $contentStreamed = false;
            $lastKeepaliveAt = microtime(true);
            $keepaliveInterval = max(2, min(60, AppConfig::int('CHAT_STREAM_HEARTBEAT_SECONDS', 8)));
            $sendKeepalive = function () use ($onKeepalive, $keepaliveInterval, &$lastKeepaliveAt): void {
                if (!$onKeepalive) {
                    return;
                }
                $now = microtime(true);
                if ($now - $lastKeepaliveAt < $keepaliveInterval) {
                    return;
                }
                $lastKeepaliveAt = $now;
                try {
                    $onKeepalive();
                } catch (Throwable $ignored) {
                }
            };

            $writeFn = function ($ch, string $chunk) use (&$buffer, &$rawResponse, &$fullContent, &$fullReasoning, &$snapshotMode, &$streamError, &$stopped, &$finishReason, &$toolCallParts, &$contentStreamed, $onDelta, $onThinking, $shouldStop, $sendKeepalive): int {
                $sendKeepalive();
                if ($shouldStop && $shouldStop()) {
                    $stopped = true;
                    return 0;
                }

                if (strlen($rawResponse) < 4000) {
                    $rawResponse .= substr($chunk, 0, 4000 - strlen($rawResponse));
                }
                $buffer .= str_replace("\r\n", "\n", $chunk);
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                    if ($line === '' || substr($line, 0, 5) !== 'data:') {
                        continue;
                    }
                    $payload = trim(substr($line, 5));
                    if ($payload === '' || $payload === '[DONE]') {
                        continue;
                    }
                    $data = json_decode($payload, true);
                    if (!is_array($data)) {
                        continue;
                    }
                    if (isset($data['error'])) {
                        $providerMessage = $data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE);
                        $streamError = 'AI API error: ' . $providerMessage;
                        return 0;
                    }

                    $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : [];
                    if (isset($choice['finish_reason']) && is_string($choice['finish_reason'])) {
                        $finishReason = $choice['finish_reason'];
                    }

                    $thinkingDelta = $this->extractThinkingDelta($data);
                    if ($thinkingDelta !== '') {
                        $thinkingDelta = $this->thinkingStreamDelta($thinkingDelta, $fullReasoning, $snapshotMode);
                        if ($thinkingDelta !== '' && $onThinking) {
                            $onThinking($thinkingDelta);
                        }
                    }

                    $delta = $this->extractContentDelta($data);
                    if ($delta !== '') {
                        $fullContent .= (string)$delta;
                        if ($onDelta && empty($toolCallParts)) {
                            $contentStreamed = true;
                            try {
                                $onDelta((string)$delta);
                            } catch (Throwable $ignored) {
                            }
                        }
                    }

                    $this->accumulateChatCompletionToolCallDeltas($data, $toolCallParts);
                }
                return strlen($chunk);
            };

            $progressFn = function (...$args) use (&$stopped, $shouldStop, $sendKeepalive): int {
                $sendKeepalive();
                if ($shouldStop && $shouldStop()) {
                    $stopped = true;
                    return 1;
                }
                return 0;
            };

            $started = microtime(true);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $jsonData,
                CURLOPT_TIMEOUT => $effectiveTimeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER => array_merge([
                    'Authorization: Bearer ' . $provider['api_key'],
                    'Content-Type: application/json',
                    'Accept: text/event-stream',
                ], $extraHeaders),
                CURLOPT_SSL_VERIFYPEER => $sslVerify,
                CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_WRITEFUNCTION => $writeFn,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => $progressFn,
            ]);

            $ok = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);
            curl_close($ch);
            $durationMs = (int)round((microtime(true) - $started) * 1000);

            if ($streamError !== null) {
                return $this->error($streamError);
            }
            if ($stopped) {
                return [
                    'status' => 'stopped',
                    'data' => $fullContent,
                    'reasoning' => $fullReasoning,
                    'tool_calls' => $this->normalizeStreamedToolCalls($toolCallParts),
                    'responses_api' => false,
                    'content_streamed' => $contentStreamed,
                ];
            }
            if ($curlError || $ok === false) {
                return $this->error('network request failed: ' . ($curlError ?: 'curl failed'));
            }
            if ($httpCode < 200 || $httpCode >= 300) {
                return $this->error($this->agentToolFailureMessage((int)$httpCode, $this->safeSubstr($rawResponse, 0, 500), $provider, false));
            }

            $toolCalls = $this->normalizeStreamedToolCalls($toolCallParts);
            $this->agentToolLog('CHAT_AGENT_STREAM_TOOL_RESPONSE', [
                'call_purpose' => $callPurpose,
                'provider_type' => (string)($provider['provider_type'] ?? ''),
                'model' => (string)($provider['model'] ?? ''),
                'http_code' => (int)$httpCode,
                'duration_ms' => $durationMs,
                'content_chars' => $this->textLength($fullContent),
                'reasoning_chars' => $this->textLength($fullReasoning),
                'finish_reason' => $finishReason,
                'tool_calls_count' => count($toolCalls),
                'tool_names' => array_values(array_filter(array_map(static function ($call): string {
                    return is_array($call) ? (string)($call['name'] ?? '') : '';
                }, $toolCalls))),
            ]);

            return [
                'status' => 'success',
                'data' => trim($fullContent),
                'reasoning' => trim($fullReasoning),
                'tool_calls' => $toolCalls,
                'assistant_message' => $this->toolAssistantMessage(trim($fullContent), $toolCalls, trim($fullReasoning)),
                'response_id' => '',
                'responses_api' => false,
                'streamed_tool_calls' => true,
                'content_streamed' => $contentStreamed,
                'provider' => [
                    'provider_type' => $provider['provider_type'] ?? '',
                    'model' => $provider['model'] ?? '',
                ],
            ];
        } catch (Throwable $e) {
            $this->agentToolLog('CHAT_AGENT_STREAM_TOOL_EXCEPTION', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ], 'error');
            return $this->error('streaming tool call failed: ' . $e->getMessage());
        }
    }

    private function agentToolFailureMessage(int $httpCode, string $providerMessage, array $provider, bool $usesResponsesApi): string {
        $providerMessage = trim($providerMessage);
        $preview = $this->safeSubstr($providerMessage, 0, 500);
        $lower = strtolower($providerMessage);
        $toolRelated = (
            strpos($lower, 'tool') !== false
            || strpos($lower, 'function') !== false
            || strpos($lower, 'tool_choice') !== false
            || strpos($lower, 'function_call') !== false
            || strpos($lower, 'functions') !== false
        );
        $unsupportedRelated = (
            strpos($lower, 'not support') !== false
            || strpos($lower, 'unsupported') !== false
            || strpos($lower, 'not enabled') !== false
            || strpos($lower, 'unknown parameter') !== false
            || strpos($lower, 'unrecognized') !== false
            || strpos($lower, 'invalid parameter') !== false
            || strpos($lower, 'invalid request') !== false
            || strpos($lower, 'extra fields') !== false
            || strpos($lower, 'not allowed') !== false
        );

        if ($toolRelated && ($unsupportedRelated || $httpCode === 400 || $httpCode === 422)) {
            $apiKind = $usesResponsesApi ? 'Responses API' : 'Chat Completions';
            return '当前模型或接口没有接受原生工具调用请求（' . $apiKind . '，HTTP ' . $httpCode . '）。请确认这个模型/中转站支持 tools/function calling，或暂时关闭 Agent Loop 使用旧工具链。原始错误：' . ($preview !== '' ? $preview : 'empty response');
        }

        if ($httpCode === 401 || $httpCode === 403) {
            return 'Agent 工具决策请求被模型接口拒绝（HTTP ' . $httpCode . '）。请检查该厂商的 API Key、权限或模型可用性。原始错误：' . ($preview !== '' ? $preview : 'empty response');
        }

        if ($httpCode === 404 || $httpCode === 405) {
            return 'Agent 工具决策请求的模型接口地址不可用（HTTP ' . $httpCode . '）。请检查厂商 base_url 是否对应支持当前模型的接口。原始错误：' . ($preview !== '' ? $preview : 'empty response');
        }

        return 'Agent 工具决策请求失败（HTTP ' . $httpCode . '）：' . ($preview !== '' ? $preview : 'empty response');
    }

    private function normalizeMessages(array $messages): array {
        $normalized = [];
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $role = (string)($message['role'] ?? '');
            if (!in_array($role, ['system', 'user', 'assistant', 'tool'], true)) {
                continue;
            }
            $toolCalls = $this->normalizeToolCalls($message['tool_calls'] ?? null);
            $toolCallId = trim((string)($message['tool_call_id'] ?? ''));
            $messageName = trim((string)($message['name'] ?? ''));
            $reasoningContent = trim((string)($message['reasoning_content'] ?? ''));
            $thinkingContent = trim((string)($message['thinking'] ?? ''));
            $content = $message['content'] ?? '';
            // 多模态：content 允许是 OpenAI 风格的 parts 数组
            // [ { type:"text", text:"..." }, { type:"image_url", image_url:{ url:"data:..." } } ]
            if (is_array($content)) {
                $cleanedParts = [];
                foreach ($content as $part) {
                    if (!is_array($part) || !isset($part['type'])) {
                        continue;
                    }
                    $type = (string)$part['type'];
                    if ($type === 'text') {
                        $text = trim((string)($part['text'] ?? ''));
                        if ($text !== '') {
                            $cleanedParts[] = ['type' => 'text', 'text' => $text];
                        }
                    } elseif ($type === 'image_url') {
                        $url = '';
                        if (isset($part['image_url']) && is_array($part['image_url'])) {
                            $url = (string)($part['image_url']['url'] ?? '');
                        } elseif (isset($part['image_url']) && is_string($part['image_url'])) {
                            $url = (string)$part['image_url'];
                        }
                        if ($url !== '') {
                            $cleanedParts[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
                        }
                    }
                }
                if (!empty($cleanedParts) || !empty($toolCalls) || $toolCallId !== '' || $messageName !== '') {
                    $entry = ['role' => $role];
                    if (!empty($cleanedParts)) {
                        $entry['content'] = $cleanedParts;
                    } else {
                        $entry['content'] = null;
                    }
                    if (!empty($toolCalls)) {
                        $entry['tool_calls'] = $toolCalls;
                    }
                    if ($role === 'assistant' && $reasoningContent !== '') {
                        $entry['reasoning_content'] = $reasoningContent;
                    }
                    if ($role === 'assistant' && $thinkingContent !== '') {
                        $entry['thinking'] = $thinkingContent;
                    }
                    if ($toolCallId !== '') {
                        $entry['tool_call_id'] = $toolCallId;
                    }
                    if ($messageName !== '') {
                        $entry['name'] = $messageName;
                    }
                    $normalized[] = $entry;
                }
                continue;
            }
            $content = trim((string)$content);
            if ($content === '' && empty($toolCalls) && $toolCallId === '' && $messageName === '') {
                continue;
            }
            $entry = ['role' => $role];
            $entry['content'] = $content !== '' ? $content : null;
            if (!empty($toolCalls)) {
                $entry['tool_calls'] = $toolCalls;
            }
            if ($role === 'assistant' && $reasoningContent !== '') {
                $entry['reasoning_content'] = $reasoningContent;
            }
            if ($role === 'assistant' && $thinkingContent !== '') {
                $entry['thinking'] = $thinkingContent;
            }
            if ($toolCallId !== '') {
                $entry['tool_call_id'] = $toolCallId;
            }
            if ($messageName !== '') {
                $entry['name'] = $messageName;
            }
            $normalized[] = $entry;
        }
        return $normalized;
    }

    private function normalizeToolCalls($toolCalls): array {
        if (!is_array($toolCalls)) {
            return [];
        }
        $normalized = [];
        foreach ($toolCalls as $toolCall) {
            if (!is_array($toolCall)) {
                continue;
            }
            $function = is_array($toolCall['function'] ?? null) ? $toolCall['function'] : [];
            $name = trim((string)($toolCall['name'] ?? $function['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $arguments = $toolCall['arguments'] ?? $function['arguments'] ?? [];
            if (is_array($arguments)) {
                $arguments = json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            }
            $normalized[] = [
                'id' => trim((string)($toolCall['id'] ?? $toolCall['tool_call_id'] ?? '')),
                'type' => 'function',
                'function' => [
                    'name' => $name,
                    'arguments' => is_string($arguments) ? $arguments : '{}',
                ],
            ];
        }
        return $normalized;
    }

    private function extractChatCompletionToolCalls(array $data): array {
        $choice = $data['choices'][0] ?? null;
        if (!is_array($choice)) {
            return [];
        }
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $rawCalls = is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [];
        $calls = [];
        foreach ($rawCalls as $rawCall) {
            if (!is_array($rawCall)) {
                continue;
            }
            $function = is_array($rawCall['function'] ?? null) ? $rawCall['function'] : [];
            $calls[] = $this->normalizeParsedToolCall(
                (string)($rawCall['id'] ?? ''),
                (string)($function['name'] ?? $rawCall['name'] ?? ''),
                $function['arguments'] ?? $rawCall['arguments'] ?? '{}',
                (string)($rawCall['id'] ?? '')
            );
        }
        return array_values(array_filter($calls, function (array $call): bool {
            return (string)($call['name'] ?? '') !== '';
        }));
    }

    private function extractResponsesToolCalls(array $data): array {
        $output = $data['output'] ?? ($data['response']['output'] ?? []);
        if (!is_array($output)) {
            return [];
        }
        if (isset($output['type']) || isset($output['name'])) {
            $output = [$output];
        }
        $calls = [];
        foreach ($output as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = strtolower((string)($item['type'] ?? ''));
            if ($type !== 'function_call' && $type !== 'tool_call' && strpos($type, 'function_call') === false) {
                continue;
            }
            $calls[] = $this->normalizeParsedToolCall(
                (string)($item['call_id'] ?? $item['id'] ?? ''),
                (string)($item['name'] ?? ''),
                $item['arguments'] ?? '{}',
                (string)($item['id'] ?? '')
            );
        }
        return array_values(array_filter($calls, function (array $call): bool {
            return (string)($call['name'] ?? '') !== '';
        }));
    }

    private function decodeJsonOrSseResponse(string $response): array {
        $decoded = json_decode($response, true);
        if (is_array($decoded)) {
            return [
                'status' => 'ok',
                'data' => $decoded,
                'format' => 'json',
            ];
        }
        $jsonError = json_last_error_msg();
        $events = $this->parseSseJsonEvents($response);
        if (empty($events)) {
            return [
                'status' => 'failed',
                'json_error' => $jsonError,
                'looks_like_sse' => strpos($response, 'data:') !== false,
            ];
        }

        $completed = null;
        $lastWithResponse = null;
        $lastEvent = null;
        $outputItems = [];
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            $lastEvent = $event;
            $type = strtolower((string)($event['type'] ?? ''));
            if (isset($event['response']) && is_array($event['response'])) {
                $lastWithResponse = $event;
                if (in_array($type, ['response.completed', 'response.done'], true)) {
                    $completed = $event;
                }
            }
            $item = null;
            if (isset($event['item']) && is_array($event['item'])) {
                $item = $event['item'];
            } elseif (isset($event['output_item']) && is_array($event['output_item'])) {
                $item = $event['output_item'];
            }
            if (is_array($item)) {
                $itemType = strtolower((string)($item['type'] ?? ''));
                if ($itemType !== '' && (strpos($itemType, 'function_call') !== false || strpos($itemType, 'tool_call') !== false || isset($item['name']))) {
                    $outputItems[] = $item;
                }
            }
        }

        $data = $completed ?: ($lastWithResponse ?: ($lastEvent ?: []));
        if (!empty($outputItems)) {
            if (isset($data['response']) && is_array($data['response'])) {
                if (empty($data['response']['output']) || !is_array($data['response']['output'])) {
                    $data['response']['output'] = $outputItems;
                }
            } elseif (empty($data['output']) || !is_array($data['output'])) {
                $data['output'] = $outputItems;
            }
        }

        return [
            'status' => is_array($data) && !empty($data) ? 'ok' : 'failed',
            'data' => is_array($data) ? $data : [],
            'format' => 'sse',
            'events' => count($events),
            'json_error' => $jsonError,
            'looks_like_sse' => true,
        ];
    }

    private function parseSseJsonEvents(string $response): array {
        $normalized = str_replace("\r\n", "\n", $response);
        $events = [];
        $dataLines = [];
        foreach (explode("\n", $normalized) as $line) {
            $line = rtrim($line, "\r");
            if ($line === '') {
                $this->appendSseJsonEvent($events, $dataLines);
                $dataLines = [];
                continue;
            }
            if (strpos($line, 'data:') !== 0) {
                continue;
            }
            $payload = trim(substr($line, 5));
            if ($payload === '' || $payload === '[DONE]') {
                continue;
            }
            $dataLines[] = $payload;
        }
        $this->appendSseJsonEvent($events, $dataLines);
        return $events;
    }

    private function appendSseJsonEvent(array &$events, array $dataLines): void {
        if (empty($dataLines)) {
            return;
        }
        $payload = implode("\n", $dataLines);
        $decoded = json_decode($payload, true);
        if (is_array($decoded)) {
            $events[] = $decoded;
        }
    }

    private function normalizeParsedToolCall(string $callId, string $name, $arguments, string $rawId = ''): array {
        $name = trim($name);
        if ($callId === '') {
            $callId = 'call_' . bin2hex(random_bytes(6));
        }
        if (is_array($arguments)) {
            $argumentArray = $arguments;
            $argumentsJson = json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        } else {
            $argumentsJson = trim((string)$arguments);
            if ($argumentsJson === '') {
                $argumentsJson = '{}';
            }
            $decoded = json_decode($argumentsJson, true);
            $argumentArray = is_array($decoded) ? $decoded : [];
        }
        return [
            'id' => $callId,
            'raw_id' => $rawId,
            'name' => $name,
            'arguments' => $argumentArray,
            'arguments_json' => $argumentsJson,
        ];
    }

    private function toolAssistantMessage(string $content, array $toolCalls, string $reasoningContent = ''): array {
        $message = [
            'role' => 'assistant',
            'content' => $content,
        ];
        $reasoningContent = trim($reasoningContent);
        if ($reasoningContent !== '') {
            $message['reasoning_content'] = $reasoningContent;
        }
        if (!empty($toolCalls)) {
            $message['tool_calls'] = [];
            foreach ($toolCalls as $call) {
                $name = trim((string)($call['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $message['tool_calls'][] = [
                    'id' => trim((string)($call['id'] ?? '')),
                    'type' => 'function',
                    'function' => [
                        'name' => $name,
                        'arguments' => (string)($call['arguments_json'] ?? '{}'),
                    ],
                ];
            }
        }
        return $message;
    }

    private function usesResponsesApi(array $provider): bool {
        $providerType = strtolower(trim((string)($provider['provider_type'] ?? '')));
        if (strpos($providerType, 'responses') !== false) {
            return true;
        }
        $path = strtolower((string)(parse_url($this->resolveRequestUrl($provider), PHP_URL_PATH) ?: ''));
        return preg_match('#/responses/?$#', $path) === 1;
    }

    private function usesChatCompletionsApi(array $provider): bool {
        $path = strtolower((string)(parse_url($this->resolveRequestUrl($provider), PHP_URL_PATH) ?: ''));
        return preg_match('#/chat/completions/?$#', $path) === 1;
    }

    private function thinkingStreamDelta(string $incoming, string &$fullReasoning, ?bool &$snapshotMode): string {
        $incoming = $this->deduplicateThinkingDelta($incoming);
        if ($incoming === '') {
            return '';
        }
        if ($fullReasoning === '') {
            $fullReasoning = $incoming;
            return $incoming;
        }
        if ($snapshotMode === null) {
            $currLen = strlen($incoming);
            $prevLen = strlen($fullReasoning);
            $snapshotMode = ($currLen > $prevLen && strncmp($incoming, $fullReasoning, $prevLen) === 0);
        }
        if ($snapshotMode) {
            $currLen = strlen($incoming);
            $prevLen = strlen($fullReasoning);
            if ($currLen <= $prevLen) {
                return '';
            }
            $delta = substr($incoming, $prevLen);
            $fullReasoning = $incoming;
            return $delta;
        }
        $fullReasoning .= $incoming;
        return $incoming;
    }

    private function accumulateChatCompletionToolCallDeltas(array $data, array &$toolCallParts): void {
        $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : [];
        $containers = [];
        if (isset($choice['delta']) && is_array($choice['delta'])) {
            $containers[] = $choice['delta'];
        }
        if (isset($choice['message']) && is_array($choice['message'])) {
            $containers[] = $choice['message'];
        }
        foreach ($containers as $container) {
            $rawCalls = $container['tool_calls'] ?? [];
            if (!is_array($rawCalls)) {
                continue;
            }
            if (isset($rawCalls['function']) || isset($rawCalls['name'])) {
                $rawCalls = [$rawCalls];
            }
            foreach ($rawCalls as $rawCall) {
                if (!is_array($rawCall)) {
                    continue;
                }
                $index = isset($rawCall['index']) ? (int)$rawCall['index'] : count($toolCallParts);
                if (!isset($toolCallParts[$index]) || !is_array($toolCallParts[$index])) {
                    $toolCallParts[$index] = [
                        'id' => '',
                        'name' => '',
                        'arguments' => '',
                    ];
                }
                if (!empty($rawCall['id'])) {
                    $toolCallParts[$index]['id'] = (string)$rawCall['id'];
                }
                $function = is_array($rawCall['function'] ?? null) ? $rawCall['function'] : [];
                if (!empty($function['name'])) {
                    $toolCallParts[$index]['name'] = (string)$function['name'];
                } elseif (!empty($rawCall['name'])) {
                    $toolCallParts[$index]['name'] = (string)$rawCall['name'];
                }
                if (array_key_exists('arguments', $function)) {
                    $toolCallParts[$index]['arguments'] .= (string)$function['arguments'];
                } elseif (array_key_exists('arguments', $rawCall)) {
                    $toolCallParts[$index]['arguments'] .= (string)$rawCall['arguments'];
                }
            }
        }
    }

    private function normalizeStreamedToolCalls(array $toolCallParts): array {
        if (empty($toolCallParts)) {
            return [];
        }
        ksort($toolCallParts);
        $calls = [];
        foreach ($toolCallParts as $part) {
            if (!is_array($part)) {
                continue;
            }
            $name = trim((string)($part['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $calls[] = $this->normalizeParsedToolCall(
                (string)($part['id'] ?? ''),
                $name,
                (string)($part['arguments'] ?? '{}'),
                (string)($part['id'] ?? '')
            );
        }
        return $calls;
    }

    private function buildResponsesInput(array $messages): array {
        $instructions = [];
        $input = [];
        foreach ($messages as $message) {
            $role = (string)($message['role'] ?? '');
            $content = $message['content'] ?? '';
            if ($role === 'system') {
                $text = $this->responsesContentToText($content);
                if ($text !== '') {
                    $instructions[] = $text;
                }
                continue;
            }

            if ($role === 'tool') {
                $output = $this->responsesContentToText($content);
                if ($output === '') {
                    $output = trim((string)$content);
                }
                if ($toolCallId !== '' && $output !== '') {
                    $input[] = [
                        'type' => 'function_call_output',
                        'call_id' => $toolCallId,
                        'output' => $output,
                    ];
                }
                continue;
            }

            if ($role === 'assistant' && !empty($toolCalls)) {
                $parts = $this->buildResponsesContentParts($content, $role);
                if (!empty($parts)) {
                    $input[] = [
                        'role' => 'assistant',
                        'content' => $parts,
                    ];
                }
                foreach ($toolCalls as $toolCall) {
                    if (!is_array($toolCall)) {
                        continue;
                    }
                    $function = is_array($toolCall['function'] ?? null) ? $toolCall['function'] : [];
                    $name = trim((string)($function['name'] ?? $toolCall['name'] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $callId = trim((string)($toolCall['id'] ?? $toolCall['tool_call_id'] ?? ''));
                    if ($callId === '') {
                        $callId = 'call_' . bin2hex(random_bytes(6));
                    }
                    $arguments = $function['arguments'] ?? $toolCall['arguments'] ?? '{}';
                    if (is_array($arguments)) {
                        $arguments = json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
                    }
                    $input[] = [
                        'type' => 'function_call',
                        'call_id' => $callId,
                        'name' => $name,
                        'arguments' => is_string($arguments) && trim($arguments) !== '' ? $arguments : '{}',
                    ];
                }
                continue;
            }

            $parts = $this->buildResponsesContentParts($content, $role);
            if (empty($parts)) {
                continue;
            }
            $input[] = [
                'role' => $role === 'assistant' ? 'assistant' : 'user',
                'content' => $parts,
            ];
        }
        if (empty($input) && !empty($instructions)) {
            $input[] = [
                'role' => 'user',
                'content' => [['type' => 'input_text', 'text' => '继续']],
            ];
        }
        return [
            'instructions' => implode("\n\n", $instructions),
            'input' => $input,
        ];
    }

    private function responsesInstructions(string $instructions): string {
        $instructions = trim($instructions);
        return $instructions !== '' ? $instructions : "Follow the user's instructions.";
    }

    private function buildResponsesContentParts($content, string $role = 'user'): array {
        $textType = $role === 'assistant' ? 'output_text' : 'input_text';
        if (!is_array($content)) {
            $text = trim((string)$content);
            return $text === '' ? [] : [['type' => $textType, 'text' => $text]];
        }
        $parts = [];
        foreach ($content as $part) {
            if (!is_array($part)) {
                continue;
            }
            $type = (string)($part['type'] ?? '');
            if ($type === 'text') {
                $text = trim((string)($part['text'] ?? ''));
                if ($text !== '') {
                    $parts[] = ['type' => $textType, 'text' => $text];
                }
            } elseif ($role !== 'assistant' && $type === 'image_url') {
                $url = '';
                if (isset($part['image_url']) && is_array($part['image_url'])) {
                    $url = (string)($part['image_url']['url'] ?? '');
                } elseif (isset($part['image_url']) && is_string($part['image_url'])) {
                    $url = (string)$part['image_url'];
                }
                if ($url !== '') {
                    $parts[] = ['type' => 'input_image', 'image_url' => $url];
                }
            }
        }
        return $parts;
    }

    private function responsesContentToText($content): string {
        if (!is_array($content)) {
            return trim((string)$content);
        }
        $texts = [];
        foreach ($content as $part) {
            if (is_array($part) && (string)($part['type'] ?? '') === 'text') {
                $text = trim((string)($part['text'] ?? ''));
                if ($text !== '') {
                    $texts[] = $text;
                }
            }
        }
        return implode("\n", $texts);
    }

    private function normalizeResponsesParams(array $params): array {
        if (array_key_exists('max_tokens', $params) && !array_key_exists('max_output_tokens', $params)) {
            $params['max_output_tokens'] = $params['max_tokens'];
            unset($params['max_tokens']);
        }
        return $params;
    }

    private function withoutReasoningParams(array $params): array {
        unset(
            $params['reasoning'],
            $params['reasoning_effort'],
            $params['thinking'],
            $params['reasoning_content'],
            $params['reasoning_summary'],
            $params['include_reasoning']
        );
        return $params;
    }

    private function normalizeOpenRouterLegacyReasoning(array &$requestBody, array $provider): void {
        if (!$this->isOpenRouterProvider($provider)) {
            return;
        }
        unset($requestBody['thinking']);
        if (!array_key_exists('reasoning_effort', $requestBody)) {
            return;
        }
        $effort = $this->normalizeOpenRouterReasoningEffort((string)$requestBody['reasoning_effort']);
        unset($requestBody['reasoning_effort']);
        if ($effort !== '' && $effort !== 'none' && !isset($requestBody['reasoning'])) {
            $requestBody['reasoning'] = ['effort' => $effort];
        }
    }

    private function applyReasoningConfig(array &$requestBody, bool $reasoningEnabled, string $providerEffort, bool $usesResponsesApi, array $provider = []): void {
        $hasThinkingField = array_key_exists('thinking', $requestBody);
        if ($usesResponsesApi) {
            unset($requestBody['reasoning_effort']);
            if ($reasoningEnabled && $providerEffort !== '' && strcasecmp($providerEffort, 'none') !== 0) {
                if (!isset($requestBody['reasoning']) || !is_array($requestBody['reasoning'])) {
                    $requestBody['reasoning'] = [];
                }
                if (!array_key_exists('effort', $requestBody['reasoning'])) {
                    $requestBody['reasoning']['effort'] = $providerEffort;
                }
                if (!array_key_exists('summary', $requestBody['reasoning'])) {
                    $requestBody['reasoning']['summary'] = 'auto';
                }
            }
            return;
        }
        if ($this->isOpenRouterProvider($provider)) {
            unset($requestBody['reasoning_effort'], $requestBody['thinking']);
            $existingReasoning = isset($requestBody['reasoning']) && is_array($requestBody['reasoning'])
                ? $requestBody['reasoning']
                : [];

            if ($reasoningEnabled) {
                $requestBody['reasoning'] = $existingReasoning;
                $effort = $this->normalizeOpenRouterReasoningEffort($providerEffort);
                if ($effort !== '' && $effort !== 'none' && !array_key_exists('effort', $requestBody['reasoning']) && !array_key_exists('max_tokens', $requestBody['reasoning'])) {
                    $requestBody['reasoning']['effort'] = $effort;
                }
                if (empty($requestBody['reasoning'])) {
                    $requestBody['reasoning']['enabled'] = true;
                }
                return;
            }

            if (!empty($existingReasoning) || ($providerEffort !== '' && strcasecmp($providerEffort, 'none') !== 0)) {
                $requestBody['reasoning'] = [
                    'effort' => 'none',
                    'exclude' => true,
                ];
            } else {
                unset($requestBody['reasoning']);
            }
            return;
        }
        if ($reasoningEnabled && $providerEffort !== '' && strcasecmp($providerEffort, 'none') !== 0) {
            if ($hasThinkingField) {
                $requestBody['thinking'] = ['type' => 'enabled'];
                unset($requestBody['reasoning_effort']);
            } else {
                $requestBody['reasoning_effort'] = $providerEffort;
            }
        } elseif ($hasThinkingField) {
            $requestBody['thinking'] = ['type' => 'disabled'];
            unset($requestBody['reasoning_effort']);
        }
    }

    private function isOpenRouterProvider(array $provider): bool {
        $providerType = strtolower(trim((string)($provider['provider_type'] ?? '')));
        if (strpos($providerType, 'openrouter') !== false) {
            return true;
        }
        $host = strtolower((string)(parse_url(ChatProviderEndpointResolver::resolveUrl($provider), PHP_URL_HOST) ?: ''));
        return $host === 'openrouter.ai' || $host === 'api.openrouter.ai' || substr($host, -14) === '.openrouter.ai';
    }

    private function resolveRequestUrl(array $provider): string {
        $url = ChatProviderEndpointResolver::resolveUrl($provider);
        if ($this->isOpenRouterProvider($provider)) {
            $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
            $path = preg_replace('#(?<!:)/+$#', '', (string)(parse_url($url, PHP_URL_PATH) ?: '')) ?? '';
            if (($host === 'openrouter.ai' || $host === 'api.openrouter.ai') && in_array($path, ['', '/', '/api', '/api/v1', '/v1'], true)) {
                return 'https://openrouter.ai/api/v1/chat/completions';
            }
        }
        return $url;
    }

    private function normalizeOpenRouterReasoningEffort(string $effort): string {
        $effort = strtolower(trim($effort));
        if ($effort === 'max' || $effort === 'x-high' || $effort === 'extra_high') {
            return 'xhigh';
        }
        return $effort;
    }

    private function extractThinkingDelta(array $data): string {
        $chunks = [];
        $choice = $data['choices'][0] ?? null;
        if (is_array($choice)) {
            foreach (['delta', 'message'] as $key) {
                if (isset($choice[$key]) && is_array($choice[$key])) {
                    $this->appendReasoningCandidates($chunks, $choice[$key]);
                }
            }
        }

        $this->appendReasoningCandidates($chunks, $data);

        $eventType = strtolower((string)($data['type'] ?? ''));
        if (isset($data['delta'])) {
            if (is_array($data['delta'])) {
                $this->appendReasoningCandidates($chunks, $data['delta']);
                $deltaType = strtolower((string)($data['delta']['type'] ?? $eventType));
                if ($this->isReasoningType($deltaType)) {
                    foreach (['text', 'content', 'value', 'delta'] as $key) {
                        if (array_key_exists($key, $data['delta'])) {
                            $text = $this->stringifyReasoningValue($data['delta'][$key]);
                            if ($text !== '') {
                                $chunks[] = $text;
                            }
                        }
                    }
                }
            } elseif ($this->isReasoningType($eventType)) {
                $text = $this->stringifyReasoningValue($data['delta']);
                if ($text !== '') {
                    $chunks[] = $text;
                }
            }
        }

        if (isset($data['content_block']) && is_array($data['content_block'])) {
            $blockType = strtolower((string)($data['content_block']['type'] ?? ''));
            if ($this->isReasoningType($blockType)) {
                foreach (['thinking', 'reasoning', 'text', 'content'] as $key) {
                    if (array_key_exists($key, $data['content_block'])) {
                        $text = $this->stringifyReasoningValue($data['content_block'][$key]);
                        if ($text !== '') {
                            $chunks[] = $text;
                        }
                    }
                }
            }
        }

        if ($this->isReasoningType($eventType)) {
            foreach (['text', 'content', 'value', 'summary'] as $key) {
                if (array_key_exists($key, $data)) {
                    $text = $this->stringifyReasoningValue($data[$key]);
                    if ($text !== '') {
                        $chunks[] = $text;
                    }
                }
            }
        }

        foreach (['part', 'item', 'output'] as $key) {
            if (!isset($data[$key]) || !is_array($data[$key])) {
                continue;
            }
            $nestedType = strtolower((string)($data[$key]['type'] ?? ''));
            if (!$this->isReasoningType($nestedType) && !$this->isReasoningType($eventType)) {
                continue;
            }
            $text = $this->stringifyReasoningValue($data[$key]);
            if ($text !== '') {
                $chunks[] = $text;
            }
        }

        if (isset($data['candidates']) && is_array($data['candidates'])) {
            $this->appendGeminiThoughtParts($chunks, $data['candidates']);
        }

        return implode('', $chunks);
    }

    /**
     * 检测并去除 thinking chunk 内部的 AABB 重复模式。
     *
     * 部分模型/中转站（kimi-k2.6 via OpenRouter、某些 gpt-5.5 中转）返回的每个
     * reasoning_content chunk 本身包含重复文本，例如：
     *   "不要不要" → "不要"
     *   "说什么说什么" → "说什么"
     *   "不吃早餐不吃早餐" → "不吃早餐"
     *   "虽然虽然" → "虽然"
     *   "胆结石胆结石" → "胆结石"
     *
     * 策略：若文本可被均分为完全相同的两半（A+A），则取一半；
     *         否则原样返回。此规则对正常 thinking 内容几乎不会误伤，
     *         因为正常文本极少恰好由两个相同片段构成。
     */
    private function deduplicateThinkingDelta(string $text): string
    {
        // 使用多字节安全的方式计算字符长度
        $len = mb_strlen($text, 'UTF-8');
        if ($len < 4) {
            return $text; // 过短，不可能是有意义的重复
        }
        if ($len % 2 !== 0) {
            return $text; // 奇数长度，无法精确对半拆分
        }

        $half = (int)($len / 2);
        $firstHalf = mb_substr($text, 0, $half, 'UTF-8');
        $secondHalf = mb_substr($text, $half, $half, 'UTF-8');

        if ($firstHalf === $secondHalf) {
            // 递归处理：防止 AAAA → AA → A 的多层嵌套重复
            return $this->deduplicateThinkingDelta($firstHalf);
        }

        return $text;
    }

    private function extractContentDelta(array $data): string {
        $delta = $data['choices'][0]['delta']['content']
            ?? $data['choices'][0]['message']['content']
            ?? $data['choices'][0]['text']
            ?? '';
        if ($delta !== '') {
            return (string)$delta;
        }

        $eventType = strtolower((string)($data['type'] ?? ''));
        if ($this->isReasoningType($eventType)) {
            return '';
        }

        if (isset($data['delta'])) {
            if (is_string($data['delta']) || is_int($data['delta']) || is_float($data['delta'])) {
                return (string)$data['delta'];
            }
            if (is_array($data['delta'])) {
                $deltaType = strtolower((string)($data['delta']['type'] ?? ''));
                if (!$this->isReasoningType($deltaType)) {
                    foreach (['text', 'content', 'value'] as $key) {
                        if (isset($data['delta'][$key]) && (is_string($data['delta'][$key]) || is_int($data['delta'][$key]) || is_float($data['delta'][$key]))) {
                            return (string)$data['delta'][$key];
                        }
                    }
                }
            }
        }

        foreach (['part', 'item', 'output'] as $key) {
            if (!isset($data[$key]) || !is_array($data[$key])) {
                continue;
            }
            $text = $this->extractTextFromResponseOutput($data[$key], false);
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    private function extractFinalContent(array $data): string {
        $choice = $data['choices'][0] ?? null;
        if (is_array($choice)) {
            if (isset($choice['message']) && is_array($choice['message'])) {
                $content = $this->stringifyContentValue($choice['message']['content'] ?? $choice['message']['text'] ?? '');
                if ($content !== '') {
                    return $content;
                }
            }
            $content = $this->stringifyContentValue($choice['text'] ?? $choice['content'] ?? '');
            if ($content !== '') {
                return $content;
            }
        }

        $content = $this->stringifyContentValue($data['output_text'] ?? '');
        if ($content !== '') {
            return $content;
        }

        if (isset($data['response']) && is_array($data['response'])) {
            if (isset($data['response']['output_text']) && is_string($data['response']['output_text'])) {
                return $data['response']['output_text'];
            }
            $content = $this->extractTextFromResponseOutput($data['response']['output'] ?? [], false);
            if ($content !== '') {
                return $content;
            }
        }

        $content = $this->extractTextFromResponseOutput($data['output'] ?? [], false);
        if ($content !== '') {
            return $content;
        }

        if (isset($data['candidates']) && is_array($data['candidates'])) {
            foreach ($data['candidates'] as $candidate) {
                if (!is_array($candidate)) {
                    continue;
                }
                $content = $this->stringifyContentValue($candidate['content']['parts'] ?? $candidate['content'] ?? $candidate['parts'] ?? '');
                if ($content !== '') {
                    return $content;
                }
            }
        }

        return '';
    }

    private function extractFinalReasoning(array $data): string {
        $reasoning = $this->extractThinkingDelta($data);
        if ($reasoning !== '') {
            return $reasoning;
        }
        if (isset($data['response']) && is_array($data['response'])) {
            $reasoning = $this->extractTextFromResponseOutput($data['response']['output'] ?? [], true);
            if ($reasoning !== '') {
                return $reasoning;
            }
        }
        return $this->extractTextFromResponseOutput($data['output'] ?? [], true);
    }

    private function isCompletedResponseEvent(array $data): bool {
        $eventType = strtolower((string)($data['type'] ?? ''));
        if (in_array($eventType, ['response.completed', 'response.done', 'response.output_text.done'], true)) {
            return true;
        }
        return isset($data['response']) && is_array($data['response']);
    }

    private function extractTextFromResponseOutput($output, bool $reasoningOnly): string {
        if (!is_array($output)) {
            return '';
        }

        if (isset($output['type']) || isset($output['content']) || isset($output['text']) || isset($output['summary'])) {
            $output = [$output];
        }

        $chunks = [];
        foreach ($output as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = strtolower((string)($item['type'] ?? ''));
            $isReasoning = $this->isReasoningType($type);
            if ($reasoningOnly && !$isReasoning) {
                continue;
            }
            if (!$reasoningOnly && $isReasoning) {
                continue;
            }

            if ($reasoningOnly) {
                $text = $this->stringifyReasoningValue($item['summary'] ?? $item);
                if ($text !== '') {
                    $chunks[] = $text;
                }
                continue;
            }

            if (isset($item['content']) && is_array($item['content'])) {
                $text = $this->extractTextFromResponseContent($item['content']);
                if ($text !== '') {
                    $chunks[] = $text;
                }
                continue;
            }
            foreach (['text', 'content', 'value'] as $key) {
                if (isset($item[$key]) && (is_string($item[$key]) || is_int($item[$key]) || is_float($item[$key]))) {
                    $chunks[] = (string)$item[$key];
                    break;
                }
            }
        }

        return implode('', $chunks);
    }

    private function extractTextFromResponseContent(array $content): string {
        if (isset($content['type']) || isset($content['text'])) {
            $content = [$content];
        }

        $chunks = [];
        foreach ($content as $part) {
            if (!is_array($part)) {
                continue;
            }
            $type = strtolower((string)($part['type'] ?? ''));
            if ($this->isReasoningType($type)) {
                continue;
            }
            if (isset($part['text']) && (is_string($part['text']) || is_int($part['text']) || is_float($part['text']))) {
                $chunks[] = (string)$part['text'];
            } elseif (isset($part['content']) && (is_string($part['content']) || is_int($part['content']) || is_float($part['content']))) {
                $chunks[] = (string)$part['content'];
            }
        }

        return implode('', $chunks);
    }

    private function stringifyContentValue($value): string {
        if ($value === null || $value === false) {
            return '';
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string)$value;
        }
        if (!is_array($value)) {
            return '';
        }

        $type = strtolower((string)($value['type'] ?? ''));
        if ($type !== '' && $this->isReasoningType($type)) {
            return '';
        }

        foreach (['output_text', 'text', 'content', 'value'] as $key) {
            if (!array_key_exists($key, $value)) {
                continue;
            }
            $text = $this->stringifyContentValue($value[$key]);
            if ($text !== '') {
                return $text;
            }
        }

        if (isset($value['parts']) && is_array($value['parts'])) {
            $text = $this->stringifyContentValue($value['parts']);
            if ($text !== '') {
                return $text;
            }
        }

        if (array_values($value) === $value) {
            $text = $this->extractTextFromResponseContent($value);
            if ($text !== '') {
                return $text;
            }
            $chunks = [];
            foreach ($value as $item) {
                $text = $this->stringifyContentValue($item);
                if ($text !== '') {
                    $chunks[] = $text;
                }
            }
            return implode('', $chunks);
        }

        return '';
    }

    /**
     * 从 delta 中提取 reasoning 候选项
     *
     * 优先级策略：
     * 1. 优先使用 reasoning_details（结构化字段，带 type 标识）
     * 2. 仅当 reasoning_details 不存在或为空时，才使用 reasoning
     * 3. 最后 fallback 到其他通用字段（兼容非 OpenRouter 模型）
     *
     * 解决问题：OpenRouter kimi-k2.6 在每个 chunk 同时返回
     *   delta.reasoning 和 delta.reasoning_details[0].text（内容相同），
     *   原逻辑两者都提取导致 thinking 文本精确翻倍。
     */
    private function appendReasoningCandidates(array &$chunks, array $container): void {
        // === 优先级1：reasoning_details（结构化字段）===
        if (isset($container['reasoning_details']) && is_array($container['reasoning_details'])) {
            $detailsContent = $this->stringifyReasoningValue($container['reasoning_details']);
            if ($detailsContent !== '') {
                $chunks[] = $detailsContent;
                return; // 已找到有效内容，跳过 reasoning 避免重复
            }
        }

        // === 优先级2：reasoning（通用字段）===
        if (isset($container['reasoning'])) {
            $reasoningContent = $this->stringifyReasoningValue($container['reasoning']);
            if ($reasoningContent !== '') {
                $chunks[] = $reasoningContent;
                return; // 同样跳过后续通用扫描，避免与 reasoning_details 冲突
            }
        }

        // === 优先级3：其他字段 fallback（兼容只返回 reasoning_content/thinking 等的模型）===
        foreach ([
            'reasoning_content',
            'reasoning_text',
            'reasoning_delta',
            'reasoning_detail',
            'reasoning_summary',
            'reasoning_summary_text',
            'thinking',
            'thinking_content',
            'thinking_text',
            'thinking_delta',
            'thought',
            'thoughts',
            'thought_content',
            'analysis',
        ] as $key) {
            if (!array_key_exists($key, $container)) {
                continue;
            }
            $text = $this->stringifyReasoningValue($container[$key]);
            if ($text !== '') {
                $chunks[] = $text;
            }
        }
    }

    private function appendGeminiThoughtParts(array &$chunks, array $candidates): void {
        if (isset($candidates['content']) || isset($candidates['parts'])) {
            $candidates = [$candidates];
        }

        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $content = isset($candidate['content']) && is_array($candidate['content']) ? $candidate['content'] : $candidate;
            $parts = $content['parts'] ?? [];
            if (isset($parts['text']) || isset($parts['content'])) {
                $parts = [$parts];
            }
            if (!is_array($parts)) {
                continue;
            }
            foreach ($parts as $part) {
                if (!is_array($part)) {
                    continue;
                }
                $partType = strtolower((string)($part['type'] ?? ''));
                if (empty($part['thought']) && !$this->isReasoningType($partType)) {
                    continue;
                }
                $text = $this->stringifyReasoningValue($part['text'] ?? $part['content'] ?? '');
                if ($text !== '') {
                    $chunks[] = $text;
                }
            }
        }
    }

    private function logStreamDebug(array $provider, array $requestBody, bool $reasoningEnabled, string $providerEffort, int $httpCode, int $curlErrno, string $curlError, string $fullContent, string $fullReasoning, array $debugStats, array $debugSamples, string $effectiveUrl = ''): void {
        AppLogger::info('CHAT_AI_STREAM_DEBUG', [
            'provider_type' => (string)($provider['provider_type'] ?? ''),
            'model' => (string)($provider['model'] ?? ''),
            'base_url_host' => $effectiveUrl !== '' ? (parse_url($effectiveUrl, PHP_URL_HOST) ?: '') : (parse_url((string)($provider['base_url'] ?? ''), PHP_URL_HOST) ?: ''),
            'effective_url_host' => $effectiveUrl !== '' ? (parse_url($effectiveUrl, PHP_URL_HOST) ?: '') : '',
            'effective_url_path' => $effectiveUrl !== '' ? (parse_url($effectiveUrl, PHP_URL_PATH) ?: '') : '',
            'reasoning_enabled' => $reasoningEnabled,
            'provider_reasoning_effort' => $providerEffort,
            'request_keys' => array_keys($requestBody),
            'outbound_request' => $this->summarizeOutboundRequest($requestBody, $this->usesResponsesApi($provider)),
            'request_messages' => $this->summarizeRequestMessages($requestBody),
            'http_code' => $httpCode,
            'curl_errno' => $curlErrno,
            'curl_error' => $curlError,
            'content_length' => $this->textLength($fullContent),
            'reasoning_length' => $this->textLength($fullReasoning),
            'stats' => $debugStats,
            'samples' => $debugSamples,
        ]);
    }

    private function summarizeStreamPayload(array $data, string $thinkingDelta, string $delta): array {
        $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : [];
        $deltaNode = isset($choice['delta']) && is_array($choice['delta']) ? $choice['delta'] : [];
        $messageNode = isset($choice['message']) && is_array($choice['message']) ? $choice['message'] : [];

        return [
            'top_keys' => array_keys($data),
            'type' => isset($data['type']) ? (string)$data['type'] : '',
            'choice_keys' => array_keys($choice),
            'delta_keys' => array_keys($deltaNode),
            'message_keys' => array_keys($messageNode),
            'content_block_keys' => isset($data['content_block']) && is_array($data['content_block']) ? array_keys($data['content_block']) : [],
            'nested_reasoning_paths' => $this->findReasoningLikePaths($data),
            'thinking_delta_length' => $this->textLength($thinkingDelta),
            'content_delta_length' => $this->textLength($delta),
            'usage_keys' => isset($data['usage']) && is_array($data['usage']) ? array_keys($data['usage']) : [],
            'usage_summary' => isset($data['usage']) && is_array($data['usage']) ? $this->summarizeUsage($data['usage']) : [],
        ];
    }

    private function payloadHasReasoningSignals(array $data): bool {
        return !empty($this->findReasoningLikePaths($data));
    }

    private function findToolLikePaths(array $data): array {
        $paths = [];
        $this->collectToolLikePaths($data, '', $paths, 0);
        return array_values(array_unique($paths));
    }

    private function summarizeOutboundRequest(array $requestBody, bool $usesResponsesApi, string $callPurpose = ''): array {
        $reasoning = $requestBody['reasoning'] ?? null;
        $thinking = $requestBody['thinking'] ?? null;
        $summary = [
            'uses_responses_api' => $usesResponsesApi,
            'call_purpose' => $callPurpose,
            'request_keys' => array_values(array_keys($requestBody)),
            'has_reasoning_effort' => array_key_exists('reasoning_effort', $requestBody),
            'reasoning_effort' => array_key_exists('reasoning_effort', $requestBody) ? (string)$requestBody['reasoning_effort'] : '',
            'has_reasoning_object' => is_array($reasoning),
            'reasoning_object_effort' => is_array($reasoning) && array_key_exists('effort', $reasoning) ? (string)$reasoning['effort'] : '',
            'reasoning_object_summary' => is_array($reasoning) && array_key_exists('summary', $reasoning) ? (string)$reasoning['summary'] : '',
            'has_thinking' => array_key_exists('thinking', $requestBody),
            'thinking_type' => is_array($thinking) && array_key_exists('type', $thinking) ? (string)$thinking['type'] : '',
            'stream' => !empty($requestBody['stream']),
            'message_count' => isset($requestBody['messages']) && is_array($requestBody['messages']) ? count($requestBody['messages']) : 0,
            'input_count' => isset($requestBody['input']) && is_array($requestBody['input']) ? count($requestBody['input']) : 0,
        ];
        $summary['has_any_reasoning_signal'] =
            $summary['has_reasoning_effort']
            || $summary['has_reasoning_object']
            || ($summary['has_thinking'] && strtolower($summary['thinking_type']) !== 'disabled');
        return $summary;
    }

    private function summarizeRequestMessages(array $requestBody): array {
        $messages = [];
        if (isset($requestBody['messages']) && is_array($requestBody['messages'])) {
            $messages = $requestBody['messages'];
        } elseif (isset($requestBody['input']) && is_array($requestBody['input'])) {
            $messages = $requestBody['input'];
        }

        $roleCounts = [];
        $roles = [];
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $role = (string)($message['role'] ?? 'unknown');
            $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
            $roles[] = $role;
        }

        return [
            'count' => count($roles),
            'role_counts' => $roleCounts,
            'tail_roles' => array_slice($roles, -8),
            'has_instructions' => isset($requestBody['instructions']) && trim((string)$requestBody['instructions']) !== '',
        ];
    }

    private function findReasoningLikePaths(array $data): array {
        $paths = [];
        $this->collectReasoningLikePaths($data, '', $paths, 0);
        return array_values(array_unique($paths));
    }

    private function collectReasoningLikePaths($value, string $path, array &$paths, int $depth): void {
        if ($depth > 5 || !is_array($value)) {
            return;
        }
        foreach ($value as $key => $child) {
            $keyText = is_int($key) ? '[' . $key . ']' : (string)$key;
            $childPath = $path === '' ? $keyText : $path . (is_int($key) ? $keyText : '.' . $keyText);
            $lower = strtolower((string)$key);
            if ($lower !== 'finish_reason' && (strpos($lower, 'reason') !== false || strpos($lower, 'think') !== false || strpos($lower, 'thought') !== false || $lower === 'analysis')) {
                $paths[] = $childPath;
            }
            $type = is_array($child) && isset($child['type']) ? strtolower((string)$child['type']) : '';
            if ($type !== '' && $this->isReasoningType($type)) {
                $paths[] = $childPath . '.type=' . $type;
            }
            $this->collectReasoningLikePaths($child, $childPath, $paths, $depth + 1);
        }
    }

    private function collectToolLikePaths($value, string $path, array &$paths, int $depth): void {
        if ($depth > 5 || !is_array($value)) {
            return;
        }
        foreach ($value as $key => $child) {
            $keyText = is_int($key) ? '[' . $key . ']' : (string)$key;
            $childPath = $path === '' ? $keyText : $path . (is_int($key) ? $keyText : '.' . $keyText);
            $lower = strtolower((string)$key);
            if (strpos($lower, 'tool') !== false || strpos($lower, 'function_call') !== false) {
                $paths[] = $childPath;
            }
            $type = is_array($child) && isset($child['type']) ? strtolower((string)$child['type']) : '';
            if ($type !== '' && (strpos($type, 'tool') !== false || strpos($type, 'function') !== false)) {
                $paths[] = $childPath . '.type=' . $type;
            }
            $this->collectToolLikePaths($child, $childPath, $paths, $depth + 1);
        }
    }

    private function summarizeUsage(array $usage): array {
        $summary = [];
        foreach ($usage as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $summary[$key] = $value;
            } elseif (is_array($value)) {
                $summary[$key] = $this->summarizeUsage($value);
            }
        }
        return $summary;
    }

    private function emptyContentSuffix(array $data): string {
        $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : [];
        $parts = [];
        $finishReason = (string)($choice['finish_reason'] ?? $data['finish_reason'] ?? '');
        if ($finishReason !== '') {
            $parts[] = 'finish_reason=' . $finishReason;
        }
        if (isset($data['usage']) && is_array($data['usage'])) {
            $usage = $this->summarizeUsage($data['usage']);
            if (!empty($usage)) {
                $parts[] = 'usage=' . json_encode($usage, JSON_UNESCAPED_UNICODE);
            }
        }
        if (empty($parts)) {
            return '';
        }
        return '（' . implode('，', $parts) . '）';
    }

    private function stringifyReasoningValue($value): string {
        if ($value === null || $value === false) {
            return '';
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        if (!is_array($value)) {
            return '';
        }

        $parts = [];
        foreach ([
            'content',
            'text',
            'value',
            'thinking',
            'reasoning',
            'reasoning_content',
            'thinking_content',
            'summary',
            'delta',
            'part',
            'item',
            'output',
        ] as $key) {
            if (!array_key_exists($key, $value)) {
                continue;
            }
            $text = $this->stringifyReasoningValue($value[$key]);
            if ($text !== '') {
                $parts[] = $text;
            }
        }

        if (empty($parts) && array_values($value) === $value) {
            foreach ($value as $item) {
                $text = $this->stringifyReasoningValue($item);
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }

        return implode('', $parts);
    }

    private function textLength(string $text): int {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }
        return strlen($text);
    }

    private function isReasoningType(string $type): bool {
        $type = strtolower($type);
        return strpos($type, 'reasoning') !== false
            || strpos($type, 'thinking') !== false
            || strpos($type, 'thought') !== false
            || $type === 'analysis';
    }

    private function error(string $message): array {
        return ['status' => 'error', 'message' => $message];
    }

    private function agentToolLog(string $code, array $context = [], string $level = 'info'): void {
        if (!class_exists('AppLogger') || !class_exists('AppConfig')) {
            return;
        }
        if (!AppConfig::bool('CHAT_AGENT_DEBUG', true)) {
            return;
        }
        if ($level === 'warning') {
            AppLogger::warning($code, $context);
            return;
        }
        if ($level === 'error') {
            AppLogger::error($code, $context);
            return;
        }
        AppLogger::info($code, $context);
    }

    private function safeSubstr(string $text, int $start, int $length): string {
        if (function_exists('mb_substr')) {
            return mb_substr($text, $start, $length, 'UTF-8');
        }
        return substr($text, $start, $length);
    }
}
