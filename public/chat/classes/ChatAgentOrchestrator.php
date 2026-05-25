<?php

class ChatAgentOrchestrator {
    private ChatToolRegistry $registry;
    private ChatAgentRunRepository $agentRunRepo;
    private ChatToolRunRepository $toolRunRepo;
    private ChatMessageRepository $messageRepo;
    private array $executors;
    private ?ChatSkillRepository $skillRepo;
    private string $currentUserContent = '';

    public function __construct(
        ChatToolRegistry $registry,
        ChatAgentRunRepository $agentRunRepo,
        ChatToolRunRepository $toolRunRepo,
        ChatMessageRepository $messageRepo,
        array $executors = [],
        ?ChatSkillRepository $skillRepo = null
    ) {
        $this->registry = $registry;
        $this->agentRunRepo = $agentRunRepo;
        $this->toolRunRepo = $toolRunRepo;
        $this->messageRepo = $messageRepo;
        $this->executors = $executors;
        $this->skillRepo = $skillRepo;
    }

    public function run(array $input): array {
        $settings = is_array($input['settings'] ?? null) ? $input['settings'] : [];
        if (empty($settings['chat.tools_enabled']) || empty($settings['chat.agent_enabled'])) {
            return $this->emptyResult();
        }
        if ((string)($input['tool_mode'] ?? 'auto') === 'off') {
            return $this->emptyResult();
        }

        $conversationId = (int)($input['conversation_id'] ?? 0);
        $userId = (int)($input['user_id'] ?? 0);
        $assistantMessageId = (int)($input['assistant_message_id'] ?? 0);
        $generationRunId = (string)($input['generation_run_id'] ?? '');
        if ($conversationId <= 0 || $userId <= 0 || $assistantMessageId <= 0) {
            return $this->emptyResult();
        }

        $provider = is_array($input['provider'] ?? null) ? $input['provider'] : [];
        if ($provider === [] || trim((string)($provider['api_key'] ?? '')) === '') {
            return $this->emptyResult();
        }

        $mainModelHasVisibleImages = !empty($input['main_model_has_visible_images']);
        $tools = $this->filterToolsForSettings($this->registry->listEnabled(), $settings, $userId, $mainModelHasVisibleImages);
        if (empty($tools)) {
            return $this->emptyResult();
        }
        $toolByName = [];
        foreach ($tools as $tool) {
            $name = trim((string)($tool['name'] ?? ''));
            if ($name !== '') {
                $tool['name'] = $name;
                $toolByName[$name] = $tool;
            }
        }

        $messages = is_array($input['messages'] ?? null) ? array_values($input['messages']) : [];
        if (empty($messages)) {
            return $this->emptyResult();
        }
        $onStatus = is_callable($input['on_status'] ?? null) ? $input['on_status'] : null;
        $onTraceDelta = is_callable($input['on_trace_delta'] ?? null) ? $input['on_trace_delta'] : null;
        $onFinalDelta = is_callable($input['on_final_delta'] ?? null) ? $input['on_final_delta'] : null;
        $onKeepalive = is_callable($input['on_keepalive'] ?? null) ? $input['on_keepalive'] : null;
        $shouldStop = is_callable($input['should_stop'] ?? null) ? $input['should_stop'] : null;
        $reasoningRequested = !empty($input['reasoning_enabled']);
        $reasoningVisible = $reasoningRequested && !empty($input['reasoning_visible']);
        $currentImageAssetIds = is_array($input['current_image_asset_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $input['current_image_asset_ids']), static fn(int $id): bool => $id > 0))
            : [];
        $currentReferenceImageAssetIds = is_array($input['current_reference_image_asset_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $input['current_reference_image_asset_ids']), static fn(int $id): bool => $id > 0))
            : [];
        $this->currentUserContent = (string)($input['content'] ?? '');
        $modeHint = $this->modeHint((string)($input['tool_mode'] ?? 'auto'), $this->currentUserContent);
        if ($modeHint !== '') {
            $messages[] = ['role' => 'system', 'content' => $modeHint];
        }
        $skillContext = $this->skillContext(array_keys($toolByName));
        if ($skillContext !== '') {
            $messages[] = ['role' => 'system', 'content' => $skillContext];
        }

        $maxToolCalls = max(3, min(10, (int)($settings['chat.agent_max_tool_calls'] ?? 6)));
        $totalTimeout = max(15, min(300, (int)($settings['chat.agent_total_timeout_seconds'] ?? 90)));
        $singleToolTimeout = max(3, min(60, (int)($settings['chat.agent_single_tool_timeout_seconds'] ?? 10)));
        $duplicateLimit = max(1, min(5, (int)($settings['chat.agent_duplicate_call_limit'] ?? 1)));
        $retryCount = max(0, min(3, (int)($settings['chat.agent_retry_count'] ?? 1)));
        $globalContextLimit = max(300, min(12000, (int)($settings['chat.agent_tool_context_chars'] ?? 2000)));

        $agentRun = $this->agentRunRepo->create($conversationId, $userId, $assistantMessageId, $generationRunId, 'agent', $maxToolCalls, $maxToolCalls, $totalTimeout);
        $agentRunId = (string)($agentRun['run_id'] ?? '');
        $client = new ChatAIClient($provider);
        $started = microtime(true);
        $steps = [];
        $attachments = [];
        $generatedFiles = [];
        $callCounts = [];
        $toolCallsExecuted = 0;
        $responsesPreviousId = '';
        $responsesInput = [];
        $usesResponsesApi = false;
        $agentTrace = [];
        $decisionRound = 0;
        $toolBudgetExhausted = false;
        $livePersistLastAt = 0.0;
        $persistLiveTraceState = function (bool $force = false) use (&$livePersistLastAt, $assistantMessageId, $userId, &$steps, $agentRun, &$agentTrace): void {
            $now = microtime(true);
            if (!$force && $now - $livePersistLastAt < 0.75) {
                return;
            }
            $this->saveStepsToMessage($assistantMessageId, $userId, $steps, $agentRun, $agentTrace, 'running');
            $livePersistLastAt = $now;
        };

        $this->log('CHAT_AGENT_LOOP_START', [
            'agent_run_id' => $agentRunId,
            'generation_run_id' => $generationRunId,
            'conversation_id' => $conversationId,
            'assistant_message_id' => $assistantMessageId,
            'user_id' => $userId,
            'model' => (string)($provider['model'] ?? ''),
            'provider_type' => (string)($provider['provider_type'] ?? ''),
            'tool_mode' => (string)($input['tool_mode'] ?? 'auto'),
            'tools_count' => count($tools),
            'max_tool_calls' => $maxToolCalls,
            'total_timeout_seconds' => $totalTimeout,
            'single_tool_timeout_seconds' => $singleToolTimeout,
            'duplicate_limit' => $duplicateLimit,
            'retry_count' => $retryCount,
            'message_count' => count($messages),
            'main_model_has_visible_images' => $mainModelHasVisibleImages,
            'reasoning_requested' => $reasoningRequested,
            'reasoning_visible' => $reasoningVisible,
        ]);
        $this->emitStatus($onStatus, 'agent_start', '正在准备工具', [
            'tools_count' => count($tools),
            'max_tool_calls' => $maxToolCalls,
        ]);

        while ($toolCallsExecuted < $maxToolCalls) {
            $remaining = $totalTimeout - (int)floor(microtime(true) - $started);
            if ($remaining <= 0) {
                $steps[] = $this->step('agent_loop', 'failed', 'Agent Loop', 'Agent tool loop timed out.', []);
                $persistLiveTraceState(true);
                $this->log('CHAT_AGENT_LOOP_TIMEOUT', [
                    'agent_run_id' => $agentRunId,
                    'conversation_id' => $conversationId,
                    'user_id' => $userId,
                    'steps' => count($steps),
                    'tool_calls_executed' => $toolCallsExecuted,
                ], 'warning');
                break;
            }

            $decisionRound++;
            $decisionTimeout = max(5, min($remaining, max(30, min($totalTimeout, 120))));
            $options = [
                'disable_reasoning' => !$reasoningRequested,
                'reasoning_enabled' => $reasoningRequested,
                'timeout_seconds' => $decisionTimeout,
                'tool_choice' => 'auto',
                'call_purpose' => 'agent_tool_loop',
                'on_delta' => $onFinalDelta,
                'on_keepalive' => $onKeepalive,
                'should_stop' => $shouldStop,
            ];
            $decisionTraceId = 'decision_' . $decisionRound;
            $decisionReasoningBuffer = '';
            if ($reasoningVisible) {
                $options['on_thinking'] = function (string $delta) use (&$decisionReasoningBuffer, &$agentTrace, $persistLiveTraceState, $decisionTraceId, $decisionRound, $onTraceDelta): void {
                    if ($delta === '') {
                        return;
                    }
                    $decisionReasoningBuffer .= $delta;
                    $agentTrace = $this->upsertTraceThought($agentTrace, $decisionTraceId, 'decision', $delta, $decisionRound);
                    $this->emitTraceDelta($onTraceDelta, 'thought_delta', [
                        'trace_id' => $decisionTraceId,
                        'phase' => 'decision',
                        'round' => $decisionRound,
                        'text' => $delta,
                    ]);
                    $persistLiveTraceState();
                };
            }
            if ($responsesPreviousId !== '' && !empty($responsesInput)) {
                $options['responses_previous_response_id'] = $responsesPreviousId;
                $options['responses_input'] = $responsesInput;
            }
            $decisionMessages = $messages;
            $budgetHint = $this->toolBudgetHint($toolCallsExecuted, $maxToolCalls);
            if ($budgetHint !== '') {
                $decisionMessages[] = ['role' => 'system', 'content' => $budgetHint];
            }

            $roundStarted = microtime(true);
            $this->log('CHAT_AGENT_DECISION_REQUEST', [
                'agent_run_id' => $agentRunId,
                'conversation_id' => $conversationId,
                'assistant_message_id' => $assistantMessageId,
                'user_id' => $userId,
                'message_count' => count($decisionMessages),
                'tools_count' => count($tools),
                'remaining_seconds' => $remaining,
                'tool_calls_executed' => $toolCallsExecuted,
                'has_responses_previous_id' => $responsesPreviousId !== '',
                'responses_input_count' => count($responsesInput),
            ]);
            $this->emitStatus($onStatus, 'decision', '正在选择工具', [
                'tool_calls_executed' => $toolCallsExecuted,
                'remaining_seconds' => $remaining,
            ]);
            $decision = $client->streamMessagesWithTools($decisionMessages, $tools, $options);
            if (($decision['status'] ?? '') === 'fallback') {
                unset($options['on_thinking'], $options['on_keepalive'], $options['should_stop'], $options['on_delta']);
                $decision = $client->completeMessagesWithTools($decisionMessages, $tools, $options);
            }
            $decisionMs = (int)round((microtime(true) - $roundStarted) * 1000);
            if (($decision['status'] ?? '') !== 'success') {
                $error = (string)($decision['message'] ?? 'model tool decision failed');
                $this->agentRunRepo->markStatus($agentRunId, $userId, 'failed', 'MODEL_TOOL_CALL_FAILED', $error);
                $this->log('CHAT_AGENT_DECISION_FAILED', [
                    'agent_run_id' => $agentRunId,
                    'conversation_id' => $conversationId,
                    'assistant_message_id' => $assistantMessageId,
                    'user_id' => $userId,
                    'duration_ms' => $decisionMs,
                    'message' => $error,
                    'steps' => count($steps),
                ], 'warning');
                if (empty($steps)) {
                    return array_merge($this->emptyResult(), [
                        'fallback_legacy' => true,
                        'error_message' => $error,
                    ]);
                }
                $steps[] = $this->step('agent_loop', 'failed', 'Agent Loop', $error, []);
                break;
            }

            $usesResponsesApi = !empty($decision['responses_api']);
            $responseId = trim((string)($decision['response_id'] ?? ''));
            if ($usesResponsesApi && $responseId !== '' && !empty($input['responses_use_previous_id'])) {
                $responsesPreviousId = $responseId;
            }
            $toolCalls = is_array($decision['tool_calls'] ?? null) ? $decision['tool_calls'] : [];
            $decisionReasoning = trim($decisionReasoningBuffer !== '' ? $decisionReasoningBuffer : (string)($decision['reasoning'] ?? ''));
            if (!empty($toolCalls) && $decisionReasoning !== '' && $decisionReasoningBuffer === '') {
                $agentTrace = $this->upsertTraceThought($agentTrace, $decisionTraceId, 'decision', $this->limitText($decisionReasoning, 1200), $decisionRound);
                $this->emitTraceDelta($onTraceDelta, 'thought_delta', [
                    'trace_id' => $decisionTraceId,
                    'phase' => 'decision',
                    'round' => $decisionRound,
                    'text' => $this->limitText($decisionReasoning, 1200),
                ]);
                $persistLiveTraceState();
            }
            $this->log('CHAT_AGENT_DECISION_RESPONSE', [
                'agent_run_id' => $agentRunId,
                'conversation_id' => $conversationId,
                'assistant_message_id' => $assistantMessageId,
                'user_id' => $userId,
                'duration_ms' => $decisionMs,
                'responses_api' => $usesResponsesApi,
                'response_id' => $responseId,
                'tool_calls_count' => count($toolCalls),
                'tool_names' => array_values(array_filter(array_map(static function ($call): string {
                    return is_array($call) ? (string)($call['name'] ?? '') : '';
                }, $toolCalls))),
                'content_chars' => $this->textLength((string)($decision['data'] ?? '')),
            ]);
            if (empty($toolCalls)) {
                $this->agentRunRepo->markStatus($agentRunId, $userId, 'completed');
                $this->saveStepsToMessage($assistantMessageId, $userId, $steps, $agentRun, $agentTrace, 'completed');
                $finalText = (string)($decision['data'] ?? '');
                $finalTextStreamed = !empty($decision['content_streamed']);
                $visibleAgentTrace = !empty($steps) ? $agentTrace : [];
                if (!empty($steps)) {
                    $this->emitStatus($onStatus, 'finalizing', '正在整理工具结果', [
                        'steps' => count($steps),
                    ]);
                }
                $this->log('CHAT_AGENT_LOOP_DONE', [
                    'agent_run_id' => $agentRunId,
                    'conversation_id' => $conversationId,
                    'assistant_message_id' => $assistantMessageId,
                    'user_id' => $userId,
                    'reason' => 'no_tool_calls',
                    'steps' => count($steps),
                    'final_text_chars' => $this->textLength($finalText),
                    'final_text_streamed' => $finalTextStreamed,
                    'responses_api' => $usesResponsesApi,
                ]);
                return [
                    'agent_run' => $agentRun,
                    'steps' => $steps,
                    'messages' => $messages,
                    'agent_trace' => $visibleAgentTrace,
                    'attachments' => $attachments,
                    'generated_files' => $generatedFiles,
                    'final_text' => $finalText,
                    'reasoning' => !empty($steps) ? '' : $decisionReasoning,
                    'should_stream_final' => false,
                    'final_text_streamed' => $finalTextStreamed,
                    'fallback_legacy' => false,
                    'responses_api' => $usesResponsesApi,
                    'tool_budget_exhausted' => false,
                    'tool_budget_remaining' => max(0, $maxToolCalls - $toolCallsExecuted),
                ];
            }

            $assistantToolMessage = is_array($decision['assistant_message'] ?? null) ? $decision['assistant_message'] : [];
            if (!empty($assistantToolMessage)) {
                $messages[] = $assistantToolMessage;
            }
            $responsesInput = [];

            foreach ($toolCalls as $toolCall) {
                $toolName = trim((string)($toolCall['name'] ?? ''));
                $callId = trim((string)($toolCall['id'] ?? ''));
                $traceId = $callId !== '' ? $callId : ('tool_' . $decisionRound . '_' . (count($steps) + 1));
                if ($callId === '') {
                    $callId = $traceId;
                }
                $arguments = is_array($toolCall['arguments'] ?? null) ? $toolCall['arguments'] : [];
                $arguments = $this->normalizeToolArguments($toolName, $arguments);
                $tool = $toolByName[$toolName] ?? null;
                $result = null;
                $savedRun = [];
                $summary = '';
                $fileId = 0;

                if ($toolCallsExecuted >= $maxToolCalls) {
                    $toolBudgetExhausted = true;
                    $summary = 'Tool call skipped because the per-message Agent tool budget was reached. Continue with the results already collected.';
                    $savedRun = $this->recordRejectedToolRun($agentRunId, $conversationId, $assistantMessageId, $userId, $toolName !== '' ? $toolName : 'unknown_tool', 'agent', $arguments, 'AGENT_TOOL_BUDGET_EXHAUSTED', $summary);
                    $step = $this->step($toolName !== '' ? $toolName : 'agent_loop', 'failed', $toolName !== '' ? $toolName : 'Agent Loop', $summary, $savedRun, $traceId);
                    $steps[] = $step;
                    $agentTrace = $this->upsertTraceTool($agentTrace, $step);
                    $this->emitTraceDelta($onTraceDelta, 'tool_failed', $this->tracePayloadFromStep($step));
                    $persistLiveTraceState(true);
                    $this->log('CHAT_AGENT_TOOL_BUDGET_EXHAUSTED', [
                        'agent_run_id' => $agentRunId,
                        'conversation_id' => $conversationId,
                        'assistant_message_id' => $assistantMessageId,
                        'user_id' => $userId,
                        'tool_name' => $toolName,
                        'call_id' => $callId,
                        'max_tool_calls' => $maxToolCalls,
                    ], 'warning');
                    $this->appendToolResult($messages, $responsesInput, $usesResponsesApi, $callId, $toolName !== '' ? $toolName : 'agent_loop', $summary);
                    continue;
                }
                $toolCallsExecuted++;

                $this->log('CHAT_AGENT_TOOL_CALL', [
                    'agent_run_id' => $agentRunId,
                    'conversation_id' => $conversationId,
                    'assistant_message_id' => $assistantMessageId,
                    'user_id' => $userId,
                    'tool_name' => $toolName,
                    'call_id' => $callId,
                    'arguments_keys' => array_keys($arguments),
                    'tool_call_index' => $toolCallsExecuted,
                ]);

                if ($tool === null) {
                    $summary = 'Tool is not enabled: ' . $toolName;
                    $savedRun = $this->recordRejectedToolRun($agentRunId, $conversationId, $assistantMessageId, $userId, $toolName, 'agent', $arguments, 'TOOL_NOT_ENABLED', $summary);
                    $step = $this->step($toolName, 'failed', $toolName, $summary, $savedRun, $traceId);
                    $steps[] = $step;
                    $agentTrace = $this->upsertTraceTool($agentTrace, $step);
                    $this->emitTraceDelta($onTraceDelta, 'tool_failed', $this->tracePayloadFromStep($step));
                    $persistLiveTraceState(true);
                    $this->log('CHAT_AGENT_TOOL_SKIPPED', [
                        'agent_run_id' => $agentRunId,
                        'conversation_id' => $conversationId,
                        'user_id' => $userId,
                        'tool_name' => $toolName,
                        'reason' => 'not_enabled',
                    ], 'warning');
                    $this->appendToolResult($messages, $responsesInput, $usesResponsesApi, $callId, $toolName, $summary);
                    continue;
                }

                $validation = ChatToolSchemaValidator::validate(is_array($tool['parameters_schema'] ?? null) ? $tool['parameters_schema'] : [], $arguments);
                if (($validation['status'] ?? '') !== 'ok') {
                    $summary = (string)($validation['error'] ?? 'Invalid tool arguments');
                    $savedRun = $this->recordRejectedToolRun($agentRunId, $conversationId, $assistantMessageId, $userId, $toolName, (string)($tool['executor_type'] ?? 'local'), $arguments, 'TOOL_ARGUMENTS_INVALID', $summary);
                    $step = $this->step($toolName, 'failed', (string)($tool['title'] ?? $toolName), $summary, $savedRun, $traceId);
                    $steps[] = $step;
                    $agentTrace = $this->upsertTraceTool($agentTrace, $step);
                    $this->emitTraceDelta($onTraceDelta, 'tool_failed', $this->tracePayloadFromStep($step));
                    $persistLiveTraceState(true);
                    $this->log('CHAT_AGENT_TOOL_ARGUMENTS_INVALID', [
                        'agent_run_id' => $agentRunId,
                        'conversation_id' => $conversationId,
                        'user_id' => $userId,
                        'tool_name' => $toolName,
                        'message' => $summary,
                    ], 'warning');
                    $this->appendToolResult($messages, $responsesInput, $usesResponsesApi, $callId, $toolName, $summary);
                    continue;
                }
                $arguments = is_array($validation['value'] ?? null) ? $validation['value'] : [];

                $callHash = $toolName . ':' . ChatToolSchemaValidator::hashArguments($arguments);
                $seen = (int)($callCounts[$callHash] ?? 0);
                if ($seen >= $duplicateLimit) {
                    $summary = 'Duplicate tool call blocked: ' . $toolName;
                    $savedRun = $this->recordRejectedToolRun($agentRunId, $conversationId, $assistantMessageId, $userId, $toolName, (string)($tool['executor_type'] ?? 'local'), $arguments, 'TOOL_DUPLICATE_BLOCKED', $summary);
                    $step = $this->step($toolName, 'failed', (string)($tool['title'] ?? $toolName), $summary, $savedRun, $traceId);
                    $steps[] = $step;
                    $agentTrace = $this->upsertTraceTool($agentTrace, $step);
                    $this->emitTraceDelta($onTraceDelta, 'tool_failed', $this->tracePayloadFromStep($step));
                    $persistLiveTraceState(true);
                    $this->log('CHAT_AGENT_TOOL_DUPLICATE_BLOCKED', [
                        'agent_run_id' => $agentRunId,
                        'conversation_id' => $conversationId,
                        'user_id' => $userId,
                        'tool_name' => $toolName,
                        'seen' => $seen,
                        'duplicate_limit' => $duplicateLimit,
                    ], 'warning');
                    $this->appendToolResult($messages, $responsesInput, $usesResponsesApi, $callId, $toolName, $summary);
                    continue;
                }
                $callCounts[$callHash] = $seen + 1;

                if (!empty($tool['requires_confirmation'])) {
                    $summary = 'Tool requires confirmation and was not executed in this version.';
                    $savedRun = $this->recordRejectedToolRun($agentRunId, $conversationId, $assistantMessageId, $userId, $toolName, (string)($tool['executor_type'] ?? 'local'), $arguments, 'TOOL_CONFIRMATION_REQUIRED', $summary);
                    $step = $this->step($toolName, 'failed', (string)($tool['title'] ?? $toolName), $summary, $savedRun, $traceId);
                    $steps[] = $step;
                    $agentTrace = $this->upsertTraceTool($agentTrace, $step);
                    $this->emitTraceDelta($onTraceDelta, 'tool_failed', $this->tracePayloadFromStep($step));
                    $persistLiveTraceState(true);
                    $this->log('CHAT_AGENT_TOOL_CONFIRMATION_REQUIRED', [
                        'agent_run_id' => $agentRunId,
                        'conversation_id' => $conversationId,
                        'user_id' => $userId,
                        'tool_name' => $toolName,
                    ], 'warning');
                    $this->appendToolResult($messages, $responsesInput, $usesResponsesApi, $callId, $toolName, $summary);
                    continue;
                }

                $executorType = (string)($tool['executor_type'] ?? 'local');
                $this->emitStatus($onStatus, 'tool_call', $this->toolStatusMessage($toolName), [
                    'tool_name' => $toolName,
                    'title' => (string)($tool['title'] ?? $toolName),
                    'tool_call_index' => $toolCallsExecuted,
                    'trace_id' => $traceId,
                ]);
                $runningStep = [
                    'trace_id' => $traceId,
                    'tool_name' => $toolName,
                    'title' => (string)($tool['title'] ?? $toolName),
                    'status' => 'running',
                    'summary' => '',
                    'arguments' => $this->publicArgumentsForStep($toolName, $arguments, $this->currentUserContent),
                    'duration_ms' => 0,
                    'tool_run_id' => 0,
                    'context_chars' => 0,
                ];
                $agentTrace = $this->upsertTraceTool($agentTrace, $runningStep);
                $this->emitTraceDelta($onTraceDelta, 'tool_started', $this->tracePayloadFromStep($runningStep));
                $persistLiveTraceState(true);
                $toolRun = $this->toolRunRepo->start($agentRunId, $conversationId, $assistantMessageId, $userId, $toolName, $executorType, $arguments);
                $this->agentRunRepo->incrementToolRound($agentRunId, $userId);
                $runStarted = microtime(true);
                $attempts = 0;
                while ($attempts <= $retryCount) {
                    $attempts++;
                    try {
                        $executor = $this->executors[$executorType] ?? null;
                        if (!$executor instanceof ChatToolExecutorInterface) {
                            throw new RuntimeException('Tool executor is not available.');
                        }
                        $result = $executor->execute($tool, $arguments, [
                            'conversation_id' => $conversationId,
                            'assistant_message_id' => $assistantMessageId,
                            'user_id' => $userId,
                            'agent_run_id' => $agentRunId,
                            'tool_run_id' => (int)($toolRun['id'] ?? 0),
                            'settings' => $settings,
                            'user_content' => $this->currentUserContent,
                            'current_image_asset_ids' => $currentImageAssetIds,
                            'current_reference_image_asset_ids' => $currentReferenceImageAssetIds,
                            'provider' => $provider,
                        ]);
                    } catch (Throwable $e) {
                        $result = [
                            'status' => 'failed',
                            'type' => 'text',
                            'error_code' => 'TOOL_EXCEPTION',
                            'error' => $e->getMessage(),
                        ];
                    }
                    if (($result['status'] ?? '') === 'completed' || !$this->shouldRetryToolResult($result, $attempts, $retryCount)) {
                        break;
                    }
                }

                $durationMs = (int)round((microtime(true) - $runStarted) * 1000);
                $toolMaxContext = max(300, min($globalContextLimit, (int)($tool['max_context_chars'] ?? $globalContextLimit)));
                if (($result['status'] ?? '') === 'completed') {
                    $summary = $this->resultSummary($result, $toolMaxContext);
                    $fileId = $this->fileIdFromResult($result);
                    if (($result['type'] ?? '') === 'image') {
                        foreach ((array)($result['data']['attachments'] ?? []) as $attachment) {
                            if (is_array($attachment) && ($attachment['kind'] ?? '') === 'image') {
                                $attachments[] = $attachment;
                            }
                        }
                    }
                    if (($result['type'] ?? '') === 'file') {
                        $files = is_array($result['data']['files'] ?? null) ? $result['data']['files'] : [];
                        if (empty($files) && is_array($result['data']['file'] ?? null)) {
                            $files = [$result['data']['file']];
                        }
                        foreach ($files as $file) {
                            if (is_array($file) && !empty($file['url'])) {
                                $generatedFiles[] = $file;
                            }
                        }
                    }
                    $savedRun = $this->toolRunRepo->complete((int)($toolRun['id'] ?? 0), $userId, $result, $durationMs, $summary, $fileId, $summary !== '', $this->textLength($summary), $attempts);
                    $step = $this->step($toolName, 'completed', (string)($tool['title'] ?? $toolName), $summary, $savedRun ?: [], $traceId);
                    $steps[] = $step;
                    $agentTrace = $this->upsertTraceTool($agentTrace, $step);
                    $this->emitTraceDelta($onTraceDelta, 'tool_completed', $this->tracePayloadFromStep($step));
                    $persistLiveTraceState(true);
                    $this->log('CHAT_AGENT_TOOL_DONE', [
                        'agent_run_id' => $agentRunId,
                        'conversation_id' => $conversationId,
                        'assistant_message_id' => $assistantMessageId,
                        'user_id' => $userId,
                        'tool_name' => $toolName,
                        'duration_ms' => $durationMs,
                        'attempts' => $attempts,
                        'summary_chars' => $this->textLength($summary),
                        'file_id' => $fileId,
                    ]);
                    if (($result['type'] ?? '') === 'image' && in_array($toolName, ['generate_image', 'edit_image'], true)) {
                        $this->agentRunRepo->markStatus($agentRunId, $userId, 'completed');
                        $this->saveStepsToMessage($assistantMessageId, $userId, $steps, $agentRun, $agentTrace, 'completed');
                        $this->log('CHAT_AGENT_LOOP_DONE', [
                            'agent_run_id' => $agentRunId,
                            'conversation_id' => $conversationId,
                            'assistant_message_id' => $assistantMessageId,
                            'user_id' => $userId,
                            'reason' => 'image_tool_completed',
                            'steps' => count($steps),
                            'tool_calls_executed' => $toolCallsExecuted,
                            'responses_api' => $usesResponsesApi,
                        ]);
                        $imageFinalText = $this->imageToolSuccessReply($toolName);
                        return [
                            'agent_run' => $agentRun,
                            'steps' => $steps,
                            'messages' => $messages,
                            'agent_trace' => $agentTrace,
                            'attachments' => $attachments,
                            'generated_files' => $generatedFiles,
                            'final_text' => $imageFinalText,
                            'should_stream_final' => false,
                            'final_text_streamed' => false,
                            'fallback_legacy' => false,
                            'responses_api' => $usesResponsesApi,
                            'tool_budget_exhausted' => false,
                            'tool_budget_remaining' => max(0, $maxToolCalls - $toolCallsExecuted),
                        ];
                    }
                } else {
                    $summary = (string)($result['error'] ?? 'Tool execution failed.');
                    $savedRun = $this->toolRunRepo->fail((int)($toolRun['id'] ?? 0), $userId, (string)($result['error_code'] ?? 'TOOL_FAILED'), $summary, $durationMs, $summary, $attempts);
                    $step = $this->step($toolName, 'failed', (string)($tool['title'] ?? $toolName), $summary, $savedRun ?: [], $traceId);
                    $steps[] = $step;
                    $agentTrace = $this->upsertTraceTool($agentTrace, $step);
                    $this->emitTraceDelta($onTraceDelta, 'tool_failed', $this->tracePayloadFromStep($step));
                    $persistLiveTraceState(true);
                    $this->log('CHAT_AGENT_TOOL_FAILED', [
                        'agent_run_id' => $agentRunId,
                        'conversation_id' => $conversationId,
                        'assistant_message_id' => $assistantMessageId,
                        'user_id' => $userId,
                        'tool_name' => $toolName,
                        'duration_ms' => $durationMs,
                        'attempts' => $attempts,
                        'error_code' => (string)($result['error_code'] ?? 'TOOL_FAILED'),
                        'message' => $summary,
                    ], 'warning');
                }
                $this->appendToolResult($messages, $responsesInput, $usesResponsesApi, $callId, $toolName, $summary);
            }
            if ($toolBudgetExhausted) {
                $messages[] = [
                    'role' => 'system',
                    'content' => $this->toolBudgetHint($maxToolCalls, $maxToolCalls),
                ];
                break;
            }
        }

        $this->agentRunRepo->markStatus($agentRunId, $userId, 'completed');
        if ($toolCallsExecuted >= $maxToolCalls) {
            $toolBudgetExhausted = true;
            $messages[] = [
                'role' => 'system',
                'content' => $this->toolBudgetHint($maxToolCalls, $maxToolCalls),
            ];
        }
        $persistLiveTraceState(true);
        $this->saveStepsToMessage($assistantMessageId, $userId, $steps, $agentRun, $agentTrace, 'completed');
        $this->log('CHAT_AGENT_LOOP_DONE', [
            'agent_run_id' => $agentRunId,
            'conversation_id' => $conversationId,
            'assistant_message_id' => $assistantMessageId,
            'user_id' => $userId,
            'reason' => 'max_tool_calls_or_stopped',
            'steps' => count($steps),
            'tool_calls_executed' => $toolCallsExecuted,
            'responses_api' => $usesResponsesApi,
            'tool_budget_exhausted' => $toolBudgetExhausted,
        ]);
        return [
            'agent_run' => $agentRun,
            'steps' => $steps,
            'messages' => $messages,
            'agent_trace' => $agentTrace,
            'attachments' => $attachments,
            'generated_files' => $generatedFiles,
            'final_text' => $usesResponsesApi ? 'Reached the maximum tool call count. I have stopped tool calls and can answer from the collected results so far.' : '',
            'should_stream_final' => !$usesResponsesApi,
            'final_text_streamed' => false,
            'fallback_legacy' => false,
            'responses_api' => $usesResponsesApi,
            'tool_budget_exhausted' => $toolBudgetExhausted,
            'tool_budget_remaining' => max(0, $maxToolCalls - $toolCallsExecuted),
        ];
    }

    private function emitStatus(?callable $onStatus, string $phase, string $message, array $payload = []): void {
        if (!$onStatus) {
            return;
        }
        try {
            $onStatus($phase, $message, $payload);
        } catch (Throwable $e) {
            $this->log('CHAT_AGENT_STATUS_CALLBACK_FAILED', [
                'phase' => $phase,
                'message' => $message,
                'error' => $e->getMessage(),
            ], 'warning');
        }
    }

    private function emitTraceDelta(?callable $onTraceDelta, string $kind, array $payload = []): void {
        if (!$onTraceDelta) {
            return;
        }
        try {
            $onTraceDelta(array_merge([
                'kind' => $kind,
                'ts' => time(),
            ], $payload));
        } catch (Throwable $e) {
            $this->log('CHAT_AGENT_TRACE_CALLBACK_FAILED', [
                'kind' => $kind,
                'error' => $e->getMessage(),
            ], 'warning');
        }
    }

    private function toolStatusMessage(string $toolName): string {
        if ($toolName === 'web_search') {
            return '正在搜索';
        }
        if ($toolName === 'fetch_url') {
            return '正在读取网页';
        }
        if ($toolName === 'analyze_image') {
            return 'Analyzing image';
        }
        if ($toolName === 'generate_image') {
            return '正在生成图片';
        }
        if ($toolName === 'edit_image') {
            return '正在修改图片';
        }
        if ($toolName === 'get_current_time') {
            return '正在读取当前时间';
        }
        if (strpos($toolName, 'create_') === 0) {
            return '正在生成文件';
        }
        return '正在调用工具';
    }

    private function filterToolsForSettings(array $tools, array $settings, int $userId = 0, bool $mainModelHasVisibleImages = false): array {
        $imageEnabled = !empty($settings['chat.image_tool_enabled']);
        $generateProviderId = (int)($settings['chat.image_tool_generate_provider_id'] ?? 0);
        $editProviderId = (int)($settings['chat.image_tool_edit_provider_id'] ?? 0);
        $analyzeProviderId = (int)($settings['chat.image_tool_analyze_provider_id'] ?? 0);
        $generateRoute = $this->imageToolProviderRoute($generateProviderId, 'generate', $userId);
        $analyzeRoute = $this->imageToolProviderRoute($analyzeProviderId, 'analyze', $userId);
        $editUsesGenerate = trim((string)($settings['chat.image_tool_edit_provider_mode'] ?? 'generate')) === 'generate';
        $editRoute = $editUsesGenerate
            ? $this->imageToolProviderRoute($generateProviderId, 'edit_reference', $userId)
            : $this->imageToolProviderRoute($editProviderId, 'edit', $userId);
        $out = [];
        foreach ($tools as $tool) {
            $name = (string)($tool['name'] ?? '');
            if ($name === 'analyze_image' && $mainModelHasVisibleImages) {
                continue;
            }
            if ($name === 'analyze_image' && (!$imageEnabled || !in_array($analyzeRoute, ['chat_completions', 'responses'], true))) {
                continue;
            }
            if ($name === 'generate_image' && (!$imageEnabled || !in_array($generateRoute, ['chat_completions', 'responses', 'images_generations'], true))) {
                continue;
            }
            if ($name === 'edit_image' && (!$imageEnabled || !in_array($editRoute, ['chat_completions', 'responses', 'images_edits'], true))) {
                continue;
            }
            if ($name === 'propose_memory_change' && (empty($settings['chat.memory_v2_enabled']) || empty($settings['chat.memory_v2_write_enabled']))) {
                continue;
            }
            $out[] = $tool;
        }
        return $out;
    }

    private function imageToolProviderRoute(int $providerId, string $operation, int $userId = 0): string {
        if ($providerId <= 0) {
            return '';
        }
        try {
            $repo = new ChatSettingsRepository(ChatDatabase::getInstance()->getPDO());
            $provider = $repo->getRuntimeProvider($providerId, $userId > 0 ? $userId : null);
            if (!$provider) {
                return '';
            }
            $route = ChatProviderEndpointResolver::routeType($provider);
            if ($route === 'chat_completions') {
                $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
                $canOutputImage = !empty($caps['output']['image']);
                $canInputImage = !empty($caps['input']['image']);
                if ($operation === 'generate') {
                    return $route;
                }
                if ($operation === 'analyze') {
                    return $canInputImage ? $route : '';
                }
                if ($operation === 'edit_reference') {
                    return $route;
                }
                if ($operation === 'edit') {
                    return $route;
                }
            }
            if ($operation === 'analyze' && $route === 'responses') {
                $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
                return !empty($caps['input']['image']) ? $route : '';
            }
            if ($operation === 'edit_reference' && $route === 'images_edits') {
                return $route;
            }
            if ($operation === 'edit_reference' && $route === 'responses') {
                return $route;
            }
            if ($operation === 'edit_reference' && $route === 'images_generations') {
                return '';
            }
            return $route;
        } catch (Throwable $e) {
            $this->log('CHAT_AGENT_IMAGE_PROVIDER_ROUTE_FAILED', [
                'provider_id' => $providerId,
                'operation' => $operation,
                'error' => $e->getMessage(),
            ], 'warning');
            return '';
        }
    }

    private function normalizeToolArguments(string $toolName, array $arguments): array {
        if (in_array($toolName, ['analyze_image', 'generate_image', 'edit_image'], true)
            && !array_key_exists('source_image_id', $arguments)
            && array_key_exists('image_id', $arguments)) {
            $arguments['source_image_id'] = $arguments['image_id'];
            unset($arguments['image_id']);
        }
        if ($toolName === 'edit_image' && !array_key_exists('instruction', $arguments)) {
            foreach (['prompt', 'edit_prompt', 'description'] as $alias) {
                if (array_key_exists($alias, $arguments) && trim((string)$arguments[$alias]) !== '') {
                    $arguments['instruction'] = $arguments[$alias];
                    break;
                }
            }
        }
        if ($toolName === 'edit_image') {
            unset($arguments['prompt'], $arguments['edit_prompt'], $arguments['description']);
        }
        if ($toolName === 'generate_image' && !array_key_exists('prompt', $arguments)) {
            foreach (['instruction', 'description'] as $alias) {
                if (array_key_exists($alias, $arguments) && trim((string)$arguments[$alias]) !== '') {
                    $arguments['prompt'] = $arguments[$alias];
                    break;
                }
            }
        }
        if ($toolName === 'generate_image') {
            unset($arguments['instruction'], $arguments['description']);
        }
        return $arguments;
    }

    private function imageToolSuccessReply(string $toolName): string {
        return $toolName === 'edit_image' ? '图片已修改。' : '图片已生成。';
    }

    private function recordRejectedToolRun(string $agentRunId, int $conversationId, int $assistantMessageId, int $userId, string $toolName, string $executorType, array $arguments, string $errorCode, string $summary): array {
        try {
            $toolRun = $this->toolRunRepo->start(
                $agentRunId,
                $conversationId,
                $assistantMessageId,
                $userId,
                $toolName !== '' ? $toolName : 'unknown_tool',
                $executorType !== '' ? $executorType : 'agent',
                $arguments
            );
            return $this->toolRunRepo->fail((int)($toolRun['id'] ?? 0), $userId, $errorCode, $summary, 0, $summary, 1) ?: [];
        } catch (Throwable $e) {
            $this->log('CHAT_AGENT_TOOL_REJECTION_RECORD_FAILED', [
                'agent_run_id' => $agentRunId,
                'conversation_id' => $conversationId,
                'assistant_message_id' => $assistantMessageId,
                'user_id' => $userId,
                'tool_name' => $toolName,
                'error_code' => $errorCode,
                'message' => $e->getMessage(),
            ], 'warning');
            return [];
        }
    }

    private function appendToolResult(array &$messages, array &$responsesInput, bool $usesResponsesApi, string $callId, string $toolName, string $content): void {
        $content = trim($content);
        if ($content === '') {
            $content = '(empty tool result)';
        }
        if ($usesResponsesApi) {
            $responsesInput[] = [
                'type' => 'function_call_output',
                'call_id' => $callId,
                'output' => $content,
            ];
        }
        $messages[] = [
            'role' => 'tool',
            'tool_call_id' => $callId,
            'name' => $toolName,
            'content' => $content,
        ];
    }

    private function shouldRetryToolResult(array $result, int $attempts, int $retryCount): bool {
        if ($attempts > $retryCount) {
            return false;
        }
        $code = strtoupper((string)($result['error_code'] ?? ''));
        if ($code === '') {
            return false;
        }
        foreach (['TIMEOUT', 'HTTP_REQUEST_FAILED', 'WEB_SEARCH_API_ERROR', 'WEB_SEARCH_EMPTY'] as $needle) {
            if (strpos($code, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    private function resultSummary(array $result, int $maxChars): string {
        $content = trim((string)($result['content'] ?? ''));
        if ($content === '' && isset($result['data']) && is_array($result['data'])) {
            $content = json_encode($result['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
        }
        if (($result['type'] ?? '') === 'file') {
            $file = is_array($result['data']['file'] ?? null) ? $result['data']['file'] : [];
            $name = trim((string)($file['name'] ?? ''));
            $url = trim((string)($file['url'] ?? ''));
            $content = 'Generated file' . ($name !== '' ? ': ' . $name : '') . ($url !== '' ? ' (' . $url . ')' : '');
        }
        if (($result['type'] ?? '') === 'image') {
            $assetIds = is_array($result['data']['asset_ids'] ?? null) ? array_values(array_map('intval', $result['data']['asset_ids'])) : [];
            $content = 'Generated image asset_id(s): ' . implode(', ', $assetIds);
            if (trim($content) === 'Generated image asset_id(s):') {
                $content = trim((string)($result['content'] ?? 'Generated image.'));
            }
        }
        return $this->limitText($content, $maxChars);
    }

    private function fileIdFromResult(array $result): int {
        $file = is_array($result['data']['file'] ?? null) ? $result['data']['file'] : [];
        return max(0, (int)($file['id'] ?? 0));
    }

    private function saveStepsToMessage(int $assistantMessageId, int $userId, array $steps, array $agentRun, array $agentTrace = [], string $status = 'completed'): void {
        if (empty($steps)) {
            if (empty($agentTrace)) {
                return;
            }
        }
        $message = $this->messageRepo->find($assistantMessageId, $userId);
        if ($message === null) {
            return;
        }
        $metadata = is_array($message['metadata'] ?? null) ? $message['metadata'] : [];
        $metadata['tool_steps'] = $steps;
        if (!empty($agentTrace)) {
            $metadata['agent_trace'] = $agentTrace;
        }
        $metadata['agent_run'] = [
            'run_id' => (string)($agentRun['run_id'] ?? ''),
            'status' => $status,
            'type' => 'agent_loop',
        ];
        $this->messageRepo->updateMetadata($assistantMessageId, $userId, $metadata);
    }

    private function upsertTraceThought(array $trace, string $traceId, string $phase, string $delta, int $round): array {
        if ($delta === '') {
            return $trace;
        }
        foreach ($trace as $index => $item) {
            if (!is_array($item) || (string)($item['type'] ?? '') !== 'thought') {
                continue;
            }
            if ((string)($item['trace_id'] ?? '') === $traceId && (string)($item['phase'] ?? '') === $phase) {
                $trace[$index]['text'] = (string)($item['text'] ?? '') . $delta;
                $trace[$index]['round'] = max(1, (int)($item['round'] ?? $round));
                return $trace;
            }
        }
        $trace[] = [
            'type' => 'thought',
            'trace_id' => $traceId,
            'phase' => $phase,
            'text' => $delta,
            'round' => max(1, $round),
        ];
        return $trace;
    }

    private function step(string $toolName, string $status, string $title, string $summary, array $toolRun, string $traceId = ''): array {
        return [
            'trace_id' => $traceId,
            'tool_name' => $toolName,
            'title' => $title !== '' ? $title : $toolName,
            'status' => $status,
            'summary' => $summary,
            'arguments' => $this->publicArgumentsForStep($toolName, is_array($toolRun['arguments_json'] ?? null) ? $toolRun['arguments_json'] : [], $this->currentUserContent),
            'tool_run_id' => (int)($toolRun['id'] ?? 0),
            'duration_ms' => (int)($toolRun['duration_ms'] ?? 0),
            'context_chars' => $this->textLength($summary),
        ];
    }

    private function tracePayloadFromStep(array $step): array {
        return [
            'trace_id' => (string)($step['trace_id'] ?? ''),
            'type' => 'tool',
            'tool_name' => (string)($step['tool_name'] ?? ''),
            'title' => (string)($step['title'] ?? ($step['tool_name'] ?? '')),
            'status' => (string)($step['status'] ?? ''),
            'summary' => $this->limitText(trim(preg_replace('/\s+/u', ' ', (string)($step['summary'] ?? '')) ?: ''), 600),
            'arguments' => is_array($step['arguments'] ?? null) ? $step['arguments'] : [],
            'duration_ms' => max(0, (int)($step['duration_ms'] ?? 0)),
            'tool_run_id' => max(0, (int)($step['tool_run_id'] ?? 0)),
            'context_chars' => max(0, (int)($step['context_chars'] ?? 0)),
        ];
    }

    private function upsertTraceTool(array $trace, array $step): array {
        $payload = $this->tracePayloadFromStep($step);
        $traceId = trim((string)($payload['trace_id'] ?? ''));
        $toolRunId = (int)($payload['tool_run_id'] ?? 0);
        foreach ($trace as $index => $item) {
            if (!is_array($item) || (string)($item['type'] ?? '') !== 'tool') {
                continue;
            }
            $sameTrace = $traceId !== '' && (string)($item['trace_id'] ?? '') === $traceId;
            $sameRun = $toolRunId > 0 && (int)($item['tool_run_id'] ?? 0) === $toolRunId;
            if ($sameTrace || $sameRun) {
                $trace[$index] = array_merge($item, $payload);
                return $trace;
            }
        }
        $trace[] = $payload;
        return $trace;
    }

    private function publicArgumentsForStep(string $toolName, array $arguments, string $userContent = ''): array {
        if ($toolName === 'web_search') {
            return array_filter([
                'query' => $this->limitText(trim((string)($arguments['query'] ?? '')), 180),
                'count' => isset($arguments['count']) ? max(0, (int)$arguments['count']) : null,
            ], static fn($value) => $value !== null && $value !== '');
        }
        if ($toolName === 'fetch_url') {
            return array_filter([
                'url' => $this->limitText(trim((string)($arguments['url'] ?? '')), 240),
                'max_chars' => isset($arguments['max_chars']) ? max(0, (int)$arguments['max_chars']) : null,
            ], static fn($value) => $value !== null && $value !== '');
        }
        if ($toolName === 'propose_memory_change') {
            return array_filter([
                'action' => $this->limitText(trim((string)($arguments['action'] ?? '')), 40),
                'kind' => $this->limitText(trim((string)($arguments['kind'] ?? '')), 40),
                'content' => $this->limitText(trim((string)($arguments['content'] ?? '')), 220),
                'target_memory_id' => isset($arguments['target_memory_id']) ? max(0, (int)$arguments['target_memory_id']) : null,
                'related_memory_ids' => is_array($arguments['related_memory_ids'] ?? null)
                    ? array_values(array_slice(array_filter(array_map('intval', $arguments['related_memory_ids']), static fn(int $id): bool => $id > 0), 0, 5))
                    : null,
            ], static fn($value) => $value !== null && $value !== '');
        }
        if ($toolName === 'analyze_image') {
            return array_filter([
                'source_image_id' => isset($arguments['source_image_id']) ? max(0, (int)$arguments['source_image_id']) : null,
                'question' => $this->limitText(trim((string)($arguments['question'] ?? '')), 240),
            ], static fn($value) => $value !== null && $value !== '');
        }
        if (in_array($toolName, ['create_txt', 'create_markdown', 'create_html', 'create_docx', 'create_xlsx', 'create_pptx'], true)) {
            $content = (string)($arguments['content'] ?? '');
            return array_filter([
                'filename' => $this->limitText(trim((string)($arguments['filename'] ?? '')), 180),
                'content_chars' => $content !== '' ? $this->textLength($content) : null,
            ], static fn($value) => $value !== null && $value !== '');
        }
        if ($toolName === 'generate_image') {
            $public = [
                'prompt' => $this->limitText(trim((string)($arguments['prompt'] ?? '')), 240),
                'source_image_id' => isset($arguments['source_image_id']) ? max(0, (int)$arguments['source_image_id']) : null,
            ];
            if ($this->imageUserMentionedSize($userContent)) {
                $public['size'] = $this->limitText(trim((string)($arguments['size'] ?? '')), 40);
            }
            if ($this->imageUserMentionedQuality($userContent)) {
                $public['quality'] = $this->limitText(trim((string)($arguments['quality'] ?? '')), 40);
            }
            if ($this->imageUserMentionedCount($userContent)) {
                $public['n'] = isset($arguments['n']) ? max(0, (int)$arguments['n']) : null;
            }
            return array_filter($public, static fn($value) => $value !== null && $value !== '');
        }
        if ($toolName === 'edit_image') {
            $public = [
                'source_image_id' => isset($arguments['source_image_id']) ? max(0, (int)$arguments['source_image_id']) : null,
                'instruction' => $this->limitText(trim((string)($arguments['instruction'] ?? '')), 240),
            ];
            if ($this->imageUserMentionedSize($userContent)) {
                $public['size'] = $this->limitText(trim((string)($arguments['size'] ?? '')), 40);
            }
            if ($this->imageUserMentionedQuality($userContent)) {
                $public['quality'] = $this->limitText(trim((string)($arguments['quality'] ?? '')), 40);
            }
            if ($this->imageUserMentionedCount($userContent)) {
                $public['n'] = isset($arguments['n']) ? max(0, (int)$arguments['n']) : null;
            }
            return array_filter($public, static fn($value) => $value !== null && $value !== '');
        }
        if ($toolName === 'get_current_time') {
            return array_filter([
                'timezone' => $this->limitText(trim((string)($arguments['timezone'] ?? '')), 80),
            ], static fn($value) => $value !== null && $value !== '');
        }

        $safe = [];
        foreach ($arguments as $key => $value) {
            $key = (string)$key;
            if (preg_match('/(content|password|secret|token|api[_-]?key|authorization)/i', $key)) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $safe[$key] = $this->limitText((string)$value, 120);
            }
            if (count($safe) >= 4) {
                break;
            }
        }
        return $safe;
    }

    private function imageUserMentionedSize(string $text): bool {
        return $text !== '' && (bool)preg_match('/(\d{2,5}\s*[x×*]\s*\d{2,5}|\d+\s*[:：]\s*\d+|比例|尺寸|分辨率|横图|竖图|横版|竖版|方图|方形|宽屏|长图|aspect|ratio|size|resolution|landscape|portrait|square)/iu', $text);
    }

    private function imageUserMentionedCount(string $text): bool {
        return $text !== '' && (bool)preg_match('/(\d+|一|二|两|三|四|五|六|七|八|九|十)\s*(张|幅|个|版|组)|\bn\s*[=:]\s*\d+/iu', $text);
    }

    private function imageUserMentionedQuality(string $text): bool {
        return $text !== '' && (bool)preg_match('/(高清|超清|高质量|低质量|清晰度|画质|quality|\bhd\b|\bstandard\b|\blow\b|\bmedium\b|\bhigh\b)/iu', $text);
    }

    private function modeHint(string $toolMode, string $content): string {
        if ($toolMode === 'force_web_search') {
            return 'The user explicitly requested web search for this turn. Prefer calling web_search before answering if current or external information is needed.';
        }
        if ($toolMode === 'force_fetch_url') {
            return 'The user explicitly requested URL reading for this turn. If the message contains a public URL, prefer calling fetch_url before answering.';
        }
        if ($toolMode === 'force_time') {
            return '';
        }
        return '';
    }

    private function toolBudgetHint(int $toolCallsExecuted, int $maxToolCalls): string {
        $maxToolCalls = max(1, $maxToolCalls);
        $remaining = max(0, $maxToolCalls - max(0, $toolCallsExecuted));
        if ($remaining <= 0) {
            return 'Tool budget for this turn is exhausted. Continue with the results already collected and answer immediately. Do not emit any more tool calls, function calls, JSON objects, XML, or protocol markup.';
        }
        if ($remaining === 1) {
            return 'Tool budget for this turn: 1 tool call remaining out of ' . $maxToolCalls . '. Use it only if it is clearly necessary; otherwise answer now using the collected results. Do not exceed the tool budget.';
        }
        return 'Tool budget for this turn: ' . $remaining . ' tool calls remaining out of ' . $maxToolCalls . '. Use tools only when needed. If the remaining budget is insufficient, answer immediately with the collected results and do not emit extra tool calls.';
    }

    private function skillContext(array $availableToolNames = []): string {
        if (!$this->skillRepo) {
            return '';
        }
        try {
            $skills = $this->skillRepo->listEnabled();
        } catch (Throwable $e) {
            return '';
        }
        if (empty($skills)) {
            return '';
        }
        $availableTools = [];
        foreach ($availableToolNames as $name) {
            $name = trim((string)$name);
            if ($name !== '') {
                $availableTools[$name] = true;
            }
        }
        $parts = ["Available skills. Use them only when the user's request fits the skill; skills constrain workflow and allowed tools, but do not force tool calls."];
        $budget = 6000;
        foreach ($skills as $skill) {
            $skillTools = array_values(array_filter(array_map('strval', (array)($skill['tools'] ?? [])), static function (string $name) use ($availableTools): bool {
                $name = trim($name);
                return $name !== '' && (empty($availableTools) || isset($availableTools[$name]));
            }));
            if (empty($skillTools)) {
                continue;
            }
            $body = $this->limitText((string)($skill['body'] ?? ''), 1000);
            $part = "Skill: " . (string)($skill['name'] ?? '')
                . "\nTitle: " . (string)($skill['title'] ?? '')
                . "\nDescription: " . (string)($skill['description'] ?? '')
                . "\nAllowed tools this turn: " . implode(', ', $skillTools)
                . "\nDo not call any tool that is not listed in \"Allowed tools this turn\", even if older workflow text mentions it."
                . "\nWorkflow:\n" . $body
                . "\nRuntime rule: if this skill is fulfilled by a create_* file tool, call that tool with the completed content and optional filename. Do not output <file> tags, function-call JSON, or protocol markup in the user-visible reply, and do not rely on assistant reply post-processing to create files.";
            if ($this->textLength(implode("\n\n", $parts)) + $this->textLength($part) > $budget) {
                break;
            }
            $parts[] = $part;
        }
        return implode("\n\n", $parts);
    }

    private function limitText(string $text, int $maxChars): string {
        $text = trim($text);
        if ($maxChars <= 0 || $text === '') {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $maxChars ? mb_substr($text, 0, $maxChars, 'UTF-8') . '...' : $text;
        }
        return strlen($text) > $maxChars ? substr($text, 0, $maxChars) . '...' : $text;
    }

    private function textLength(string $text): int {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }
        return strlen($text);
    }

    private function log(string $code, array $context = [], string $level = 'info'): void {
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

    private function emptyResult(): array {
        return [
            'agent_run' => null,
            'steps' => [],
            'messages' => [],
            'agent_trace' => [],
            'attachments' => [],
            'generated_files' => [],
            'final_text' => '',
            'should_stream_final' => false,
            'final_text_streamed' => false,
            'fallback_legacy' => false,
            'responses_api' => false,
            'tool_budget_exhausted' => false,
            'tool_budget_remaining' => 0,
        ];
    }
}
