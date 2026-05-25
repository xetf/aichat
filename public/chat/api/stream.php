<?php

require_once __DIR__ . '/bootstrap.php';

@ignore_user_abort(true);

chatRequireMethod(['POST']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$body = chatReadJsonBody();
$conversationId = isset($body['conversation_id']) ? (int)$body['conversation_id'] : 0;
$content = trim((string)($body['content'] ?? ''));
$reasoningEnabled = !empty($body['reasoning']);
$providerIdOverride = isset($body['provider_id']) && $body['provider_id'] !== '' ? (int)$body['provider_id'] : null;
$mode = trim((string)($body['mode'] ?? 'send'));
$rawAttachments = isset($body['attachments']) && is_array($body['attachments']) ? $body['attachments'] : [];
$rawImageOptions = isset($body['image_options']) && is_array($body['image_options']) ? $body['image_options'] : [];
$editMessageId = isset($body['edit_message_id']) ? (int)$body['edit_message_id'] : 0;
$rawReferences = isset($body['references']) && is_array($body['references']) ? $body['references'] : [];
$toolMode = strtolower(trim((string)($body['tool_mode'] ?? 'auto')));
if (!in_array($toolMode, ['auto', 'off', 'force_web_search', 'force_fetch_url', 'force_time'], true)) {
    $toolMode = 'auto';
}
$streamStarted = false;
$runId = '';
$assistantMessage = null;
$isFirstUserMessage = false;
$diagnosticsEnabled = false;
$diagnosticsTurnId = '';

if (!in_array($mode, ['send', 'regenerate', 'edit'], true)) {
    Response::error('VALIDATION_FAILED', '无效的生成模式', 400);
    exit;
}
if (in_array($mode, ['send', 'edit'], true) && $content === '' && empty($rawAttachments)) {
    Response::error('VALIDATION_FAILED', '消息内容不能为空', 400);
    exit;
}
if ($mode === 'regenerate' && $conversationId <= 0) {
    Response::error('VALIDATION_FAILED', '重新生成需要指定会话', 400);
    exit;
}
if ($mode === 'edit' && ($conversationId <= 0 || $editMessageId <= 0)) {
    Response::error('VALIDATION_FAILED', '编辑重答需要指定会话和消息', 400);
    exit;
}
if ($content !== '' && function_exists('mb_strlen') && mb_strlen($content, 'UTF-8') > 12000) {
    Response::error('VALIDATION_FAILED', '消息内容过长', 400);
    exit;
}

$pdo = ChatDatabase::getInstance()->getPDO();
$conversationRepo = new ChatConversationRepository($pdo);
$messageRepo = new ChatMessageRepository($pdo);
$settingsRepo = new ChatSettingsRepository($pdo);
$runRepo = new ChatGenerationRunRepository($pdo);
$memoryRepo = new ChatMemoryRepository($pdo);
$globalPromptRepo = new ChatGlobalPromptRepository($pdo);
$summaryChunkRepo = new ChatSummaryChunkRepository($pdo);
$imageStorage = new ChatImageStorageService($pdo);
$toolRepo = new ChatToolRepository($pdo);
$agentRunRepo = new ChatAgentRunRepository($pdo);
$toolRunRepo = new ChatToolRunRepository($pdo);

try {
    $settingsRepo->ensureChatEnabled();

    if ($conversationId > 0) {
        $conversation = $conversationRepo->findForUser($conversationId, $userId);
        if ($conversation === null) {
            Response::error('NOT_FOUND', '会话不存在或无权访问', 404);
            exit;
        }
    } else {
        $conversation = $conversationRepo->create($userId);
        $conversationId = (int)$conversation['id'];
    }

    if ($runRepo->findActiveForConversation($conversationId, $userId) !== null) {
        Response::error('GENERATION_RUNNING', '当前会话正在生成，请等待完成或先停止生成', 409);
        exit;
    }

    $settingsRepo->enforceDailyUserLimit($userId);

    $provider = null;
    if ($providerIdOverride !== null) {
        $candidate = $settingsRepo->getRuntimeProvider($providerIdOverride, $userId);
        if ($candidate === null) {
            Response::error('VALIDATION_FAILED', '所选模型不可用、未对你开放或配置不完整', 400);
            exit;
        }
        $provider = $candidate;
    } else {
        $provider = $settingsRepo->getRuntimeProvider(null, $userId);
    }

    if ($provider === null) {
        Response::error('CHAT_PROVIDER_NOT_CONFIGURED', '聊天模型未配置，请先在后台聊天设置中配置模型', 500);
        exit;
    }

    // 说明：大部分中转站的“画图模型”不走 /v1/images/generations，而是走 chat/completions，
    // 只是在 message 返回 markdown 图片 / base64 。所以这里不再拦截 output.image=true，
    // 由各个中转供商自行决定返回格式。
    $diagnosticsEnabled = ChatStreamDiagnostics::enabled($provider);
    if ($diagnosticsEnabled) {
        $diagnosticsTurnId = 'chat-' . date('Ymd-His') . '-u' . $userId . '-c' . $conversationId . '-' . bin2hex(random_bytes(3));
        $GLOBALS['chat_stream_diagnostics_turn_id'] = $diagnosticsTurnId;
        ChatStreamDiagnostics::log($diagnosticsTurnId, 'stream_start', [
            'user_id' => $userId,
            'conversation_id' => $conversationId,
            'mode' => $mode,
            'reasoning_requested' => $reasoningEnabled,
            'provider_id' => (int)($provider['id'] ?? 0),
            'provider_type' => (string)($provider['provider_type'] ?? ''),
            'model' => (string)($provider['model'] ?? ''),
            'tool_mode' => $toolMode,
            'attachments' => count($rawAttachments),
            'references' => count($rawReferences),
        ]);
    }
    $providerCaps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
    $reasoningStatusOnly = !empty($providerCaps['features']['reasoning_status_only']);
    $imageOutputEnabled = !empty($providerCaps['output']['image']);
    $imageApiMode = ChatProviderEndpointResolver::routeType($provider);
    if ($imageOutputEnabled && $imageApiMode === 'images_generations') {
        Response::error('FEATURE_NOT_AVAILABLE', '当前图像模型配置为 Images Generations，请使用图片生成接口。', 400);
        exit;
    }
    $chatCompletionImageMode = $imageOutputEnabled && $imageApiMode === 'chat_completions';
    if ($chatCompletionImageMode) {
        $reasoningEnabled = false;
    }
    if ($diagnosticsEnabled) {
        ChatStreamDiagnostics::log($diagnosticsTurnId, 'provider_features', [
            'reasoning_after_provider_rules' => $reasoningEnabled,
            'reasoning_status_only' => $reasoningStatusOnly,
            'image_output_enabled' => $imageOutputEnabled,
            'image_api_mode' => $imageApiMode,
        ]);
    }
    $settings = $settingsRepo->getAll(true);
    $imageToolMaterialAvailable = !empty($settings['chat.agent_enabled'])
        && !empty($settings['chat.tools_enabled'])
        && $toolMode !== 'off'
        && $settingsRepo->imageToolInputEnabledForUser($userId);
    $imageToolAllowsImageInput = $imageToolMaterialAvailable
        && (!empty($providerCaps['input']['image']) || !empty($providerCaps['input']['image_tool']));
    $imageOptions = sanitizeImageOptions($rawImageOptions, $providerCaps);

    // 附件校验 + 规整
    $sanitizedAttachments = sanitizeAttachments($rawAttachments, $providerCaps, $imageToolAllowsImageInput);
    $modelContextAttachments = chatFilterAttachmentsForModel($sanitizedAttachments, $providerCaps);
    $references = sanitizeReferences($rawReferences);
    $contextLimit = max(1, min(50, (int)($settings['chat.recent_context_limit'] ?? 20)));
    if ($chatCompletionImageMode) {
        $contextLimit = min($contextLimit, 8);
    }

    if ($mode === 'regenerate') {
        if ($conversationId <= 0) {
            Response::error('VALIDATION_FAILED', '重新生成需要指定会话', 400);
            exit;
        }
        $lastAssistant = $messageRepo->findLastAssistant($conversationId, $userId);
        if ($lastAssistant === null) {
            Response::error('VALIDATION_FAILED', '暂无可重新生成的回复', 400);
            exit;
        }
        $userMessage = $messageRepo->findPreviousUserMessage($conversationId, $userId, (int)$lastAssistant['id']);
        if ($userMessage === null) {
            Response::error('VALIDATION_FAILED', '未找到可重新生成的问题', 400);
            exit;
        }
        $messageRepo->deleteAssistant((int)$lastAssistant['id'], $userId);
        $content = (string)$userMessage['content'];
    } elseif ($mode === 'edit') {
        $targetMessage = $messageRepo->findUserMessage($editMessageId, $userId);
        if ($targetMessage === null || (int)$targetMessage['conversation_id'] !== $conversationId) {
            Response::error('NOT_FOUND', '要编辑的消息不存在或无权访问', 404);
            exit;
        }
        $lastUserMessage = $messageRepo->findLastUserMessage($conversationId, $userId);
        if ($lastUserMessage === null || (int)$lastUserMessage['id'] !== (int)$targetMessage['id']) {
            Response::error('VALIDATION_FAILED', '仅支持编辑上一条用户消息', 400);
            exit;
        }
        $isFirstUserMessage = false;
        $userMetadata = [];
        $userMessage = $messageRepo->createEditedUserVersion($editMessageId, $userId, $content, $sanitizedAttachments, $userMetadata);
        if ($userMessage === null) {
            Response::error('SERVER_ERROR', '创建编辑版本失败', 500);
            exit;
        }
        if (!empty($sanitizedAttachments)) {
            $displayAttachments = $imageStorage->localizeAttachments($sanitizedAttachments, $userId, $conversationId, (int)$userMessage['id'], 'user', 'user_upload');
            $userMessage = $messageRepo->updateAttachments((int)$userMessage['id'], $userId, $displayAttachments) ?? $userMessage;
        }
        $userMessage = $messageRepo->withVersionInfo($userMessage);
        $conversationRepo->touch($conversationId, $userId);
    } else {
        $isFirstUserMessage = $messageRepo->countUserMessages($conversationId, $userId) === 0;
        $userMetadata = [];
        $userMessage = $messageRepo->add($conversationId, $userId, 'user', $content, 'completed', '', $userMetadata, $sanitizedAttachments);
        if (!empty($sanitizedAttachments)) {
            $displayAttachments = $imageStorage->localizeAttachments($sanitizedAttachments, $userId, $conversationId, (int)$userMessage['id'], 'user', 'user_upload');
            $userMessage = $messageRepo->updateAttachments((int)$userMessage['id'], $userId, $displayAttachments) ?? $userMessage;
        }
        if ($isFirstUserMessage && $content !== '') {
            $conversation = $conversationRepo->updateTitleFromFirstMessage($conversationId, $userId, $content) ?? $conversation;
        } else {
            $conversationRepo->touch($conversationId, $userId);
        }
    }
    $requestNow = app_now();
    $resolvedReferences = resolveReferences($references, $messageRepo, $imageStorage, $userId, $conversationId, $content, $providerCaps, $requestNow, $imageToolAllowsImageInput);
    $mainModelVisibleImageAttachments = array_merge(
        $modelContextAttachments,
        is_array($resolvedReferences['model_attachments'] ?? null) ? $resolvedReferences['model_attachments'] : []
    );
    $mainModelHasVisibleImages = chatHasImageAttachments($mainModelVisibleImageAttachments);
    if (hasResolvedReferences($resolvedReferences['references']) && in_array($mode, ['send', 'edit'], true)) {
        $metadata = is_array($userMessage['metadata'] ?? null) ? $userMessage['metadata'] : [];
        $metadata['references'] = $resolvedReferences['references'];
        $userMessage = $messageRepo->updateMetadata((int)$userMessage['id'], $userId, $metadata) ?? $userMessage;
    }
    if ($mode === 'edit') {
        $userMessage = $messageRepo->withVersionInfo($userMessage);
    }

    $statusOnlyActive = $reasoningEnabled && $reasoningStatusOnly;
    $runMetadata = chatBuildGenerationMetadata($provider, $reasoningEnabled, $statusOnlyActive, $mode);
    $assistantBaseMetadata = chatBuildAssistantBaseMetadata($runMetadata, $statusOnlyActive, 'thinking');
    $run = $runRepo->create($conversationId, $userId, null, $runMetadata);
    $runId = (string)$run['run_id'];
    $assistantFields = isset($userMessage['id']) ? [
        'parent_user_message_id' => (int)$userMessage['id'],
        'sort_order' => (float)($userMessage['sort_order'] ?? 0) + 1,
    ] : [];
    $assistantMessage = $messageRepo->add($conversationId, $userId, 'assistant', '', 'streaming', '', $assistantBaseMetadata, [], $assistantFields);
    $runRepo->attachAssistantMessage($runId, $userId, (int)$assistantMessage['id']);
    if ($diagnosticsEnabled) {
        ChatStreamDiagnostics::log($diagnosticsTurnId, 'messages_created', [
            'run_id' => $runId,
            'user_message_id' => (int)($userMessage['id'] ?? 0),
            'assistant_message_id' => (int)$assistantMessage['id'],
            'is_first_user_message' => $isFirstUserMessage,
        ]);
    }
    // ====== 上下文组装 + token 预算切 ======
    $memoryV2Store = null;
    if (!empty($settings['chat.memory_v2_enabled'])) {
        try {
            $memoryV2Store = new ChatMemoryV2Store(ChatMemoryV2Database::getInstance()->getPDO());
        } catch (Throwable $memoryV2Error) {
            AppLogger::warning('CHAT_MEMORY_V2_STORE_UNAVAILABLE', ['message' => $memoryV2Error->getMessage(), 'user_id' => $userId]);
        }
    }
    $contextBuilder = new ChatContextBuilder($messageRepo, $memoryRepo, $globalPromptRepo, $settingsRepo, $summaryChunkRepo, $memoryV2Store);
    $contextBuild = $contextBuilder->build([
        'conversation_id' => $conversationId,
        'user_id' => $userId,
        'conversation' => $conversation,
        'provider' => $provider,
        'provider_caps' => $providerCaps,
        'settings' => $settings,
        'chat_completion_image_mode' => $chatCompletionImageMode,
        'request_now' => $requestNow,
        'content' => $content,
        'mode' => $mode,
        'user_message' => $userMessage,
        'assistant_message' => $assistantMessage,
        'resolved_references' => $resolvedReferences,
        'sanitized_attachments' => $modelContextAttachments,
        'context_limit' => $contextLimit,
    ]);
    $contextMessages = $contextBuild['messages'];
    $contextBuildDiagnostics = $contextBuild['diagnostics'];
    $globalPromptDiagnostics = $contextBuildDiagnostics['global_prompt_context'] ?? [];
    $memoryDiagnostics = $contextBuildDiagnostics['memory_context'] ?? [];

    if (function_exists('session_write_close')) {
        session_write_close();
    }

    chatStartStream();
    $streamStarted = true;
    chatSendEvent('message_start', [
        'conversation' => $conversation,
        'user_message' => $userMessage,
        'assistant_message' => $assistantMessage,
        'run_id' => $runId,
        'mode' => $mode,
        'reasoning' => $reasoningEnabled,
        'reasoning_status_only' => $reasoningEnabled && $reasoningStatusOnly,
        'tool_steps' => [],
    ]);

    $toolRegistry = new ChatToolRegistry($toolRepo);
    $toolExecutors = [
        'local' => new ChatLocalToolExecutor(),
        'http' => new ChatHttpToolExecutor(),
        'mcp' => new ChatMcpToolExecutor(),
    ];
    $toolResult = ['agent_run' => null, 'steps' => [], 'context_message' => ''];
    $agentAttachments = [];
    $agentGeneratedFiles = [];
    $toolSteps = [];
    $agentTrace = [];
    $agentDirectFinalText = '';
    $agentDirectFinalTextStreamed = false;
    $agentDirectFinalReasoning = '';
    $agentStreamedFinalText = '';
    $agentConfigured = !empty($settings['chat.agent_enabled']);
    $agentEnabled = $agentConfigured && !empty($settings['chat.tools_enabled']) && $toolMode !== 'off';
    $runLegacyTools = false;
    $legacyWillInjectTime = false;

    chatAgentDebugLog('CHAT_AGENT_STREAM_GATE', [
        'run_id' => $runId,
        'conversation_id' => $conversationId,
        'assistant_message_id' => (int)$assistantMessage['id'],
        'user_id' => $userId,
        'agent_enabled' => $agentEnabled,
        'agent_configured' => $agentConfigured,
        'tools_enabled' => !empty($settings['chat.tools_enabled']),
        'tool_mode' => $toolMode,
        'legacy_tools_allowed' => $runLegacyTools,
    ]);

    if (!$legacyWillInjectTime) {
        $timeResult = chatRunAgentTimeContext($toolExecutors['local'], $agentRunRepo, $toolRunRepo, $messageRepo, [
            'conversation_id' => $conversationId,
            'assistant_message_id' => (int)$assistantMessage['id'],
            'generation_run_id' => $runId,
            'user_id' => $userId,
        ]);
        if (!empty($timeResult['context_message'])) {
            $contextMessages[] = ['role' => 'system', 'content' => (string)$timeResult['context_message']];
        }
        chatAgentDebugLog('CHAT_TIME_CONTEXT_DONE', [
            'run_id' => $runId,
            'conversation_id' => $conversationId,
            'assistant_message_id' => (int)$assistantMessage['id'],
            'user_id' => $userId,
            'agent_configured' => $agentConfigured,
            'time_steps' => count(is_array($timeResult['steps'] ?? null) ? $timeResult['steps'] : []),
            'has_context_message' => !empty($timeResult['context_message']),
            'context_messages_after_time' => count($contextMessages),
        ]);
    }

    if ($agentEnabled) {
        $sendAgentStatus = function (string $phase, string $message, array $payload = []) use ($runId, $conversationId, $assistantMessage, $userId): void {
            chatSendEvent('agent_status', array_merge([
                'phase' => $phase,
                'message' => $message,
                'run_id' => $runId,
                'conversation_id' => $conversationId,
                'assistant_message_id' => (int)$assistantMessage['id'],
                'user_id' => $userId,
                'ts' => time(),
            ], $payload));
        };
        $sendAgentTraceDelta = function (array $payload) use ($runId, $conversationId, $assistantMessage, $userId): void {
            chatSendEvent('agent_trace_delta', array_merge([
                'run_id' => $runId,
                'conversation_id' => $conversationId,
                'assistant_message_id' => (int)$assistantMessage['id'],
                'user_id' => $userId,
                'ts' => time(),
            ], $payload));
        };
        $agentLastStopCheckAt = 0.0;
        $agentStopRequested = false;
        $agentShouldStop = function () use ($runRepo, $runId, $userId, &$agentLastStopCheckAt, &$agentStopRequested): bool {
            if ($agentStopRequested) {
                return true;
            }
            $now = microtime(true);
            if ($now - $agentLastStopCheckAt < 0.25) {
                return false;
            }
            $agentLastStopCheckAt = $now;
            $agentStopRequested = $runRepo->isStopRequested($runId, $userId);
            return $agentStopRequested;
        };
        chatAgentDebugLog('CHAT_AGENT_STREAM_START', [
            'run_id' => $runId,
            'conversation_id' => $conversationId,
            'assistant_message_id' => (int)$assistantMessage['id'],
            'user_id' => $userId,
            'model' => (string)($provider['model'] ?? ''),
            'provider_type' => (string)($provider['provider_type'] ?? ''),
            'context_messages_before_time' => count($contextMessages),
            'main_model_has_visible_images' => $mainModelHasVisibleImages,
        ]);

        $agentToolCallingDeclared = !empty($providerCaps['features']['function_calling'])
            || !empty($providerCaps['features']['tool_calling'])
            || !empty($providerCaps['features']['tools']);
        if (!$agentToolCallingDeclared) {
            chatAgentDebugLog('CHAT_AGENT_PROVIDER_TOOL_CAPABILITY_UNDECLARED', [
                'run_id' => $runId,
                'conversation_id' => $conversationId,
                'assistant_message_id' => (int)$assistantMessage['id'],
                'user_id' => $userId,
                'provider_id' => (int)($provider['id'] ?? 0),
                'model' => (string)($provider['model'] ?? ''),
                'provider_type' => (string)($provider['provider_type'] ?? ''),
            ], 'warning');
        }

        $recentImageContext = chatBuildRecentImageContext($imageStorage, $userId, $conversationId, !empty($settings['chat.image_tool_enabled']), $mainModelHasVisibleImages);
        $currentUploadedImageToolContext = chatBuildCurrentUploadedImageToolContext($userMessage, $providerCaps, $imageToolAllowsImageInput);
        if ($currentUploadedImageToolContext !== '') {
            $contextMessages[] = ['role' => 'system', 'content' => $currentUploadedImageToolContext];
        }
        if ($recentImageContext !== '') {
            $contextMessages[] = ['role' => 'system', 'content' => $recentImageContext];
        }

        $agentOrchestrator = new ChatAgentOrchestrator(
            $toolRegistry,
            $agentRunRepo,
            $toolRunRepo,
            $messageRepo,
            $toolExecutors,
            new ChatSkillRepository()
        );
        $agentContextMessages = chatMergeSystemMessages($contextMessages);
        $agentContextBeforeFlatten = count($agentContextMessages);
        $agentContextMessages = chatMaybeFlattenReasoningContext($agentContextMessages, $provider, $reasoningEnabled);
        $agentContextFlattened = count($agentContextMessages) < $agentContextBeforeFlatten;
        if ($agentContextFlattened) {
            chatAgentDebugLog('CHAT_AGENT_REASONING_CONTEXT_FLATTENED', [
                'run_id' => $runId,
                'conversation_id' => $conversationId,
                'assistant_message_id' => (int)$assistantMessage['id'],
                'user_id' => $userId,
                'messages_before' => $agentContextBeforeFlatten,
                'messages_after' => count($agentContextMessages),
            ]);
        }
        $agentResult = $agentOrchestrator->run([
            'conversation_id' => $conversationId,
            'assistant_message_id' => (int)$assistantMessage['id'],
            'generation_run_id' => $runId,
            'user_id' => $userId,
            'content' => $content,
            'settings' => $settings,
            'provider' => $provider,
            'messages' => $agentContextMessages,
            'tool_mode' => $toolMode,
            'on_status' => $sendAgentStatus,
            'on_trace_delta' => $sendAgentTraceDelta,
            'on_final_delta' => function (string $delta) use (&$agentStreamedFinalText): void {
                if ($delta === '') {
                    return;
                }
                $agentStreamedFinalText .= $delta;
                chatSendEvent('delta', ['text' => $delta]);
            },
            'on_keepalive' => function () use ($statusOnlyActive): void {
                chatSendEvent('heartbeat', [
                    'ts' => time(),
                    'reasoning_status_only' => $statusOnlyActive,
                ]);
            },
            'should_stop' => $agentShouldStop,
            'reasoning_enabled' => $reasoningEnabled,
            'reasoning_visible' => $reasoningEnabled && !$reasoningStatusOnly,
            'main_model_has_visible_images' => $mainModelHasVisibleImages,
            'current_image_asset_ids' => chatImageAssetIdsFromMessage($userMessage),
            'current_reference_image_asset_ids' => chatReferencedImageAssetIdsFromMessage($userMessage),
        ]);
        $agentSteps = is_array($agentResult['steps'] ?? null) ? $agentResult['steps'] : [];
        if (!empty($agentSteps)) {
            $toolSteps = array_merge($toolSteps, $agentSteps);
        }
        $agentTrace = !empty($toolSteps)
            ? chatBuildAgentTrace($toolSteps, is_array($agentResult['agent_trace'] ?? null) ? $agentResult['agent_trace'] : [])
            : [];
        $toolResult = [
            'agent_run' => $agentResult['agent_run'] ?? null,
            'steps' => $toolSteps,
            'agent_trace' => $agentTrace,
            'context_message' => '',
        ];
        if (!empty($agentResult['messages']) && is_array($agentResult['messages'])) {
            $contextMessages = array_values($agentResult['messages']);
        }
        if (!empty($agentResult['tool_budget_exhausted'])) {
            $contextMessages[] = [
                'role' => 'system',
                'content' => 'The Agent tool-call budget for this turn has been exhausted. Answer now using the collected tool results. Do not emit tool calls, function-call JSON, XML, DSML, or any protocol markup in the user-visible reply.',
            ];
        }
        if (!empty($agentResult['final_text'])) {
            $agentDirectFinalText = (string)$agentResult['final_text'];
            $agentDirectFinalReasoning = isset($agentResult['reasoning']) ? (string)$agentResult['reasoning'] : '';
            $agentDirectFinalTextStreamed = !empty($agentResult['final_text_streamed']);
            if ($agentDirectFinalTextStreamed && $agentStreamedFinalText !== '') {
                $agentDirectFinalText = $agentStreamedFinalText;
            }
        }
        if (!empty($agentResult['attachments']) && is_array($agentResult['attachments'])) {
            foreach ($agentResult['attachments'] as $attachment) {
                if (is_array($attachment) && ($attachment['kind'] ?? '') === 'image') {
                    $agentAttachments[] = $attachment;
                }
            }
        }
        if (!empty($agentResult['generated_files']) && is_array($agentResult['generated_files'])) {
            foreach ($agentResult['generated_files'] as $file) {
                if (is_array($file) && !empty($file['url'])) {
                    $agentGeneratedFiles[] = $file;
                }
            }
        }
        if (!empty($agentResult['fallback_legacy'])) {
            chatAgentDebugLog('CHAT_AGENT_LEGACY_FALLBACK_BLOCKED', [
                'run_id' => $runId,
                'conversation_id' => $conversationId,
                'assistant_message_id' => (int)$assistantMessage['id'],
                'user_id' => $userId,
                'message' => (string)($agentResult['error_message'] ?? ''),
            ], 'warning');
            $fallbackMessage = trim((string)($agentResult['error_message'] ?? ''));
            if ($fallbackMessage === '') {
                $fallbackMessage = 'Agent tool decision failed before any tool could run.';
            }
            $contextMessages[] = [
                'role' => 'system',
                'content' => "Agent tool decision failed. Do not claim that web search or URL reading succeeded. Error: " . $fallbackMessage,
            ];
            $toolSteps[] = [
                'tool_name' => 'agent_loop',
                'title' => 'Agent Loop',
                'status' => 'failed',
                'summary' => $fallbackMessage,
                'tool_run_id' => 0,
                'duration_ms' => 0,
                'context_chars' => chatTextLength($fallbackMessage),
            ];
            if ($agentDirectFinalText === '') {
                $agentDirectFinalText = chatBuildAgentFailureReply($fallbackMessage);
            }
        }
        if (!empty($toolSteps) && $agentDirectFinalText === '') {
            $sendAgentStatus('finalizing', '正在整理工具结果');
        }
        $agentTrace = !empty($toolSteps) ? chatBuildAgentTrace($toolSteps, $agentTrace) : [];
        $toolResult['steps'] = $toolSteps;
        $toolResult['agent_trace'] = $agentTrace;
        chatAgentDebugLog('CHAT_AGENT_STREAM_RESULT', [
            'run_id' => $runId,
            'conversation_id' => $conversationId,
            'assistant_message_id' => (int)$assistantMessage['id'],
            'user_id' => $userId,
            'agent_steps' => count($agentSteps),
            'total_tool_steps' => count($toolSteps),
            'has_direct_final_text' => $agentDirectFinalText !== '',
            'direct_final_text_chars' => chatTextLength($agentDirectFinalText),
            'agent_trace' => count($agentTrace),
            'fallback_legacy_requested' => !empty($agentResult['fallback_legacy']),
            'legacy_tools_allowed' => false,
            'context_messages_after_agent' => count($contextMessages),
        ]);
    }

    if (!$runLegacyTools && !empty($toolSteps)) {
        $agentTrace = chatBuildAgentTrace($toolSteps, $agentTrace);
        $agentToolContext = chatBuildAgentToolContextMessage($toolSteps);
        if ($agentToolContext !== '') {
            $contextMessages[] = ['role' => 'system', 'content' => $agentToolContext];
        }
    }

    $systemMessagesBeforeMerge = chatCountRoleMessages($contextMessages, 'system');
    $contextMessages = chatMergeSystemMessages($contextMessages);
    $systemMessagesAfterMerge = chatCountRoleMessages($contextMessages, 'system');
    $runMetadata['global_prompt_context'] = $globalPromptDiagnostics;
    $runMetadata['memory_context'] = $memoryDiagnostics;
    $runMetadata['context_build'] = $contextBuildDiagnostics;
    $runMetadata['context_system_messages_before_merge'] = $systemMessagesBeforeMerge;
    $runMetadata['context_system_messages_after_merge'] = $systemMessagesAfterMerge;
    $runMetadata['context_system_messages_merged'] = $systemMessagesBeforeMerge > $systemMessagesAfterMerge;

    $beforeFlattenCount = count($contextMessages);
    $contextMessages = chatMaybeFlattenReasoningContext($contextMessages, $provider, $reasoningEnabled);
    $runMetadata['reasoning_context_flattened'] = count($contextMessages) < $beforeFlattenCount;
    $assistantBaseMetadata = chatBuildAssistantBaseMetadata($runMetadata, $statusOnlyActive, 'thinking');
    $runRepo->updateMetadata($runId, $userId, $runMetadata);
    $usagePromptTokens = ChatTokenizer::estimateMessages($contextMessages);

    if (!empty($toolSteps)) {
        $agentTrace = chatBuildAgentTrace($toolSteps, $agentTrace);
        chatSendEvent('tool_steps', ['steps' => $toolSteps, 'agent_trace' => $agentTrace]);
    }
    if ($diagnosticsEnabled) {
        ChatStreamDiagnostics::log($diagnosticsTurnId, 'model_context_ready', [
            'run_id' => $runId,
            'assistant_message_id' => (int)$assistantMessage['id'],
            'context_message_count' => count($contextMessages),
            'usage_prompt_tokens_estimate' => $usagePromptTokens,
            'tool_steps' => count($toolSteps),
            'has_tool_context_message' => !empty($toolResult['context_message']),
            'reasoning_context_flattened' => !empty($runMetadata['reasoning_context_flattened']),
        ]);
    }

    $client = new ChatAIClient($provider);
    $lastStopCheckAt = 0.0;
    $stopRequested = false;
    $partialReply = '';
    $partialReasoning = '';
    $lastPartialSavedAt = 0.0;
    $persistPartial = function (bool $force = false) use (&$partialReply, &$partialReasoning, &$lastPartialSavedAt, $messageRepo, $assistantMessage, $userId, $reasoningEnabled, $reasoningStatusOnly, $toolSteps, &$agentTrace, &$assistantBaseMetadata, $diagnosticsEnabled, $diagnosticsTurnId): void {
        if ($partialReply === '' && $partialReasoning === '') {
            return;
        }
        $now = microtime(true);
        if (!$force && $now - $lastPartialSavedAt < 0.8) {
            return;
        }
        $statusOnlyActive = $reasoningEnabled && $reasoningStatusOnly;
        $messageRepo->updateAssistant((int)$assistantMessage['id'], $userId, $partialReply, 'streaming', $statusOnlyActive ? '' : $partialReasoning, array_merge($assistantBaseMetadata, [
            'streaming_partial' => true,
            'reasoning_status_only' => $statusOnlyActive,
            'reasoning_status' => $statusOnlyActive ? 'thinking' : '',
            'tool_steps' => $toolSteps,
            'agent_trace' => $agentTrace,
        ]));
        if ($diagnosticsEnabled) {
            ChatStreamDiagnostics::log($diagnosticsTurnId, 'persist_partial', [
                'assistant_message_id' => (int)$assistantMessage['id'],
                'force' => $force,
                'reply_chars' => ChatStreamDiagnostics::textLength($partialReply),
                'reasoning_chars' => ChatStreamDiagnostics::textLength($partialReasoning),
                'reasoning_saved' => !$statusOnlyActive,
                'status_only_active' => $statusOnlyActive,
            ]);
        }
        $lastPartialSavedAt = $now;
    };
    $onThinking = ($reasoningEnabled && !$reasoningStatusOnly) ? function (string $delta) use (&$partialReasoning, &$agentTrace, $persistPartial, $diagnosticsEnabled, $diagnosticsTurnId, $assistantMessage): void {
        $partialReasoning .= $delta;
        if ($diagnosticsEnabled) {
            ChatStreamDiagnostics::log($diagnosticsTurnId, 'stream_php_thinking', [
                'assistant_message_id' => (int)$assistantMessage['id'],
                'delta' => ChatStreamDiagnostics::textSummary($delta, 4000),
                'reasoning_total_chars' => ChatStreamDiagnostics::textLength($partialReasoning),
            ]);
        }
        if (!empty($agentTrace)) {
            chatAppendAgentTraceThought($agentTrace, 'final_thought', 'final', $delta);
            chatSendEvent('agent_trace_delta', [
                'kind' => 'final_thought_delta',
                'trace_id' => 'final_thought',
                'phase' => 'final',
                'text' => $delta,
            ]);
        } else {
            chatSendEvent('thinking', ['text' => $delta]);
        }
        $persistPartial();
    } : null;

    if ($agentDirectFinalText !== '') {
        $partialReply = $agentDirectFinalText;
        $partialReasoning = $agentDirectFinalReasoning;
        if (!$agentDirectFinalTextStreamed) {
            chatSendEvent('delta', ['text' => $agentDirectFinalText]);
        }
        $result = ['status' => 'success', 'data' => $agentDirectFinalText, 'reasoning' => $agentDirectFinalReasoning];
    } else {
        $result = $client->streamMessages($contextMessages, function (string $delta) use (&$partialReply, $persistPartial, $diagnosticsEnabled, $diagnosticsTurnId, $assistantMessage): void {
        $partialReply .= $delta;
        if ($diagnosticsEnabled) {
            ChatStreamDiagnostics::log($diagnosticsTurnId, 'stream_php_delta', [
                'assistant_message_id' => (int)$assistantMessage['id'],
                'delta' => ChatStreamDiagnostics::textSummary($delta, 4000),
                'reply_total_chars' => ChatStreamDiagnostics::textLength($partialReply),
            ]);
        }
        chatSendEvent('delta', ['text' => $delta]);
        $persistPartial();
    }, [
        'call_purpose' => 'chat_stream',
        'reasoning_enabled' => $reasoningEnabled,
        'extra_request_params' => $imageOptions,
        'on_thinking' => $onThinking,
        'diagnostics_enabled' => $diagnosticsEnabled,
        'diagnostics_turn_id' => $diagnosticsTurnId,
        'diagnostics_context' => [
            'run_id' => $runId,
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'assistant_message_id' => (int)$assistantMessage['id'],
            'mode' => $mode,
            'tool_steps' => count($toolSteps),
        ],
        'on_keepalive' => function () use ($statusOnlyActive): void {
            chatSendEvent('heartbeat', [
                'ts' => time(),
                'reasoning_status_only' => $statusOnlyActive,
            ]);
        },
        'on_request_metadata' => function (array $requestSummary) use (&$runMetadata, &$assistantBaseMetadata, $runRepo, $runId, $userId, $messageRepo, $assistantMessage, $statusOnlyActive, $toolSteps, &$agentTrace): void {
            $runMetadata['outbound_request'] = $requestSummary;
            $runMetadata['outbound_has_reasoning_signal'] = !empty($requestSummary['has_any_reasoning_signal']);
            $runRepo->updateMetadata($runId, $userId, $runMetadata);
            $assistantBaseMetadata = chatBuildAssistantBaseMetadata($runMetadata, $statusOnlyActive, 'thinking');
            $messageRepo->updateAssistant((int)$assistantMessage['id'], $userId, '', 'streaming', '', array_merge($assistantBaseMetadata, [
                'tool_steps' => $toolSteps,
                'agent_trace' => $agentTrace,
            ]));
        },
        'should_stop' => function () use ($runRepo, $runId, $userId, &$lastStopCheckAt, &$stopRequested): bool {
            if ($stopRequested) {
                return true;
            }
            $now = microtime(true);
            if ($now - $lastStopCheckAt < 0.25) {
                return false;
            }
            $lastStopCheckAt = $now;
            $stopRequested = $runRepo->isStopRequested($runId, $userId);
            return $stopRequested;
        },
        ]);
    }
    $persistPartial(true);

    if (is_array($result) && ($result['status'] ?? '') === 'stopped') {
        $reply = (string)($result['data'] ?? '');
        $rawReasoning = isset($result['reasoning']) ? (string)$result['reasoning'] : '';
        $reasoning = $reasoningEnabled ? $rawReasoning : '';
        if ($diagnosticsEnabled) {
            ChatStreamDiagnostics::log($diagnosticsTurnId, 'stream_result', [
                'status' => 'stopped',
                'assistant_message_id' => (int)$assistantMessage['id'],
                'reply_chars' => ChatStreamDiagnostics::textLength($reply),
                'raw_reasoning_chars' => ChatStreamDiagnostics::textLength($rawReasoning),
                'saved_reasoning_chars' => ChatStreamDiagnostics::textLength($reasoning),
            ]);
        }
        $cancelledMetadata = array_merge($assistantBaseMetadata, [
            'stopped' => true,
            'reasoning_status_only' => $statusOnlyActive,
            'reasoning_status' => $statusOnlyActive ? 'cancelled' : '',
            'tool_steps' => $toolSteps,
            'agent_trace' => $agentTrace,
        ]);
        $cancelledMetadata['request']['reasoning_observed'] = trim($rawReasoning) !== '';
        $cancelledMetadata['request']['reasoning_chars'] = chatTextLength($rawReasoning);
        $runMetadata['reasoning_observed'] = $cancelledMetadata['request']['reasoning_observed'];
        $runMetadata['reasoning_chars'] = $cancelledMetadata['request']['reasoning_chars'];
        $runMetadata['result_status'] = 'stopped';
        $runRepo->updateMetadata($runId, $userId, $runMetadata);
        $savedAssistant = $messageRepo->updateAssistant((int)$assistantMessage['id'], $userId, $reply, 'cancelled', $reasoning, $cancelledMetadata);
        // 将对应的 user message 也标记为 cancelled，避免下一轮上下文出现「有问无答」的不完整对话
        if (!empty($userMessage['id'])) {
            $messageRepo->updateStatus((int)$userMessage['id'], $userId, 'cancelled');
        }
        $runRepo->markStatus($runId, $userId, 'stopped');
        $conversationRepo->touch($conversationId, $userId);
        try {
            $ledger = new ChatUsageLedger($pdo);
            $ledger->record($userId, [
                'call_type' => $chatCompletionImageMode ? 'image_chat' : 'chat',
                'status' => 'cancelled',
                'provider' => $provider,
                'provider_id' => (int)($provider['id'] ?? 0),
                'conversation_id' => $conversationId,
                'message_id' => (int)$assistantMessage['id'],
                'reasoning' => $reasoningEnabled,
                'prompt_tokens' => $usagePromptTokens,
                'completion_tokens' => ChatTokenizer::estimate($reply . "\n" . $reasoning),
                'total_tokens' => $usagePromptTokens + ChatTokenizer::estimate($reply . "\n" . $reasoning),
                'metadata' => [
                    'mode' => $mode,
                    'tool_steps' => count($toolSteps),
                    'image_mode' => $chatCompletionImageMode,
                ],
            ]);
        } catch (Throwable $ledgerError) {
            AppLogger::warning('CHAT_LEDGER_FAILED', ['message' => $ledgerError->getMessage(), 'user_id' => $userId]);
        }
        chatSendEvent('message_cancelled', [
            'reply' => $reply,
            'reasoning' => $reasoning,
            'assistant_message' => $savedAssistant,
            'user_message' => !empty($userMessage['id']) ? $messageRepo->find((int)$userMessage['id'], $userId) : null,
            'conversation' => $conversationRepo->findForUser($conversationId, $userId),
        ]);
        chatSendEvent('done', ['ok' => true, 'stopped' => true]);
        exit;
    }

    if (!is_array($result) || ($result['status'] ?? '') !== 'success') {
        $message = is_array($result) ? (string)($result['message'] ?? '大模型调用失败') : '大模型返回格式异常';
        if ($diagnosticsEnabled) {
            ChatStreamDiagnostics::log($diagnosticsTurnId, 'stream_result', [
                'status' => 'failed',
                'assistant_message_id' => (int)$assistantMessage['id'],
                'message' => $message,
                'partial_reply_chars' => ChatStreamDiagnostics::textLength($partialReply),
                'partial_reasoning_chars' => ChatStreamDiagnostics::textLength($partialReasoning),
            ]);
        }
        $failedMetadata = array_merge($assistantBaseMetadata, [
            'error' => $message,
            'reasoning_status_only' => $statusOnlyActive,
            'reasoning_status' => $statusOnlyActive ? 'failed' : '',
            'tool_steps' => $toolSteps,
            'agent_trace' => $agentTrace,
        ]);
        $failedMetadata['request']['reasoning_observed'] = trim($partialReasoning) !== '';
        $failedMetadata['request']['reasoning_chars'] = chatTextLength($partialReasoning);
        $runMetadata['reasoning_observed'] = $failedMetadata['request']['reasoning_observed'];
        $runMetadata['reasoning_chars'] = $failedMetadata['request']['reasoning_chars'];
        $runMetadata['result_status'] = 'failed';
        $runRepo->updateMetadata($runId, $userId, $runMetadata);
        $failed = $messageRepo->updateAssistant((int)$assistantMessage['id'], $userId, $partialReply, 'failed', $reasoningEnabled ? $partialReasoning : '', $failedMetadata);
        if ($runId !== '') {
            $runRepo->markStatus($runId, $userId, 'failed');
        }
        chatSendEvent('error', ['code' => 'LLM_REQUEST_FAILED', 'message' => $message, 'assistant_message' => $failed]);
        exit;
    }

    $reply = (string)$result['data'];
    $assistantAttachments = $agentAttachments;
    if ($chatCompletionImageMode && trim($reply) !== '') {
        try {
            $localizedImages = $imageStorage->localizeMarkdownImages($reply, $userId, $conversationId, (int)$assistantMessage['id'], 'assistant');
            $reply = (string)$localizedImages['content'];
            $localizedAttachments = is_array($localizedImages['attachments'] ?? null) ? $localizedImages['attachments'] : [];
            if (!empty($localizedAttachments)) {
                $assistantAttachments = array_merge($assistantAttachments, $localizedAttachments);
            }
        } catch (Throwable $imageError) {
            AppLogger::warning('CHAT_ASSISTANT_IMAGE_LOCALIZE_FAILED', ['message' => $imageError->getMessage(), 'conversation_id' => $conversationId, 'user_id' => $userId]);
        }
    }
    $rawReasoning = isset($result['reasoning']) ? (string)$result['reasoning'] : '';
    $reasoning = $reasoningEnabled ? $rawReasoning : '';
    if ($diagnosticsEnabled) {
        ChatStreamDiagnostics::log($diagnosticsTurnId, 'stream_result', [
            'status' => 'success',
            'assistant_message_id' => (int)$assistantMessage['id'],
            'reply_chars' => ChatStreamDiagnostics::textLength($reply),
            'raw_reasoning_chars' => ChatStreamDiagnostics::textLength($rawReasoning),
            'saved_reasoning_chars' => ChatStreamDiagnostics::textLength($reasoning),
            'reasoning_status_only' => $reasoningStatusOnly,
        ]);
    }
    $agentTrace = !empty($toolSteps) ? chatBuildAgentTrace($toolSteps, $agentTrace) : [];
    $assistantMetadata = array_merge($assistantBaseMetadata, [
        'reasoning_status_only' => $statusOnlyActive,
        'reasoning_status' => $statusOnlyActive ? 'done' : '',
        'tool_steps' => $toolSteps,
        'agent_trace' => $agentTrace,
    ]);
    $assistantMetadata['request']['reasoning_observed'] = trim($rawReasoning) !== '';
    $assistantMetadata['request']['reasoning_chars'] = chatTextLength($rawReasoning);
    if (!empty($agentGeneratedFiles)) {
        $assistantMetadata['generated_files'] = $agentGeneratedFiles;
    }
    if (!empty($toolSteps)) {
        $reply = chatCleanAgentToolProtocolReply($reply, $toolSteps);
    }
    if (chatHasImageAttachments($assistantAttachments) || chatHadImageToolStep($toolSteps)) {
        $reply = chatCleanImageToolReply($reply, $assistantAttachments, $toolSteps);
    }
    $runMetadata['reasoning_observed'] = $assistantMetadata['request']['reasoning_observed'];
    $runMetadata['reasoning_chars'] = $assistantMetadata['request']['reasoning_chars'];
    $runMetadata['result_status'] = 'completed';
    $runRepo->updateMetadata($runId, $userId, $runMetadata);
    $savedAssistant = $messageRepo->updateAssistant((int)$assistantMessage['id'], $userId, $reply, 'completed', $reasoning, $assistantMetadata, $assistantAttachments);
    $runRepo->markStatus($runId, $userId, 'completed');
    $conversationRepo->touch($conversationId, $userId);

    try {
        $ledger = new ChatUsageLedger($pdo);
        $usageCompletionTokens = ChatTokenizer::estimate($reply . "\n" . $reasoning);
        $ledger->record($userId, [
            'call_type' => $chatCompletionImageMode ? 'image_chat' : 'chat',
            'status' => 'completed',
            'provider' => $provider,
            'provider_id' => (int)($provider['id'] ?? 0),
            'conversation_id' => $conversationId,
            'message_id' => (int)$assistantMessage['id'],
            'reasoning' => $reasoningEnabled,
            'prompt_tokens' => $usagePromptTokens,
            'completion_tokens' => $usageCompletionTokens,
            'total_tokens' => $usagePromptTokens + $usageCompletionTokens,
            'metadata' => [
                'mode' => $mode,
                'tool_steps' => count($toolSteps),
                'image_mode' => $chatCompletionImageMode,
            ],
        ]);
    } catch (Throwable $ledgerError) {
        AppLogger::warning('CHAT_LEDGER_FAILED', ['message' => $ledgerError->getMessage(), 'user_id' => $userId]);
    }

    chatSendEvent('message_end', [
        'reply' => $reply,
        'reasoning' => $reasoning,
        'assistant_message' => $savedAssistant,
        'conversation' => $conversationRepo->findForUser($conversationId, $userId),
    ]);

    if ($isFirstUserMessage && $content !== '' && trim($reply) !== '') {
        try {
            $titleProvider = $settingsRepo->getTitleRuntimeProviderForUser($userId) ?: $provider;
            $titleService = new ChatTitleService($conversationRepo, new ChatAIClient($titleProvider));
            $titledConversation = $titleService->maybeGenerate($conversationId, $userId, $content, $reply);
            if ($titledConversation !== null) {
                chatSendEvent('conversation_title', [
                    'conversation' => $titledConversation,
                ]);
            }
        } catch (Throwable $titleError) {
            AppLogger::warning('CHAT_TITLE_GENERATION_FAILED', ['message' => $titleError->getMessage(), 'conversation_id' => $conversationId, 'user_id' => $userId]);
        }
    }

    chatSendEvent('done', ['ok' => true]);

    // 自动记忆：done 事件已发，客户端已经断开，这里同步跑（伪异步）。
    // 内部全程 try/catch + AppLogger，绝不会向上抛错。
    try {
        $autoExtractor = new ChatMemoryAutoExtractor($conversationRepo, $messageRepo, $memoryRepo, $settingsRepo);
        $autoExtractor->maybeExtract($conversationId, $userId, $settings);
    } catch (Throwable $autoMemoryError) {
        AppLogger::warning('CHAT_AUTO_MEMORY_OUTER_FAILED', ['message' => $autoMemoryError->getMessage(), 'conversation_id' => $conversationId, 'user_id' => $userId]);
    }

    try {
        // 摘要优先使用「记忆 / 摘要专用提供商」；fallback 到当前对话用的 provider
        // 自动记忆先跑，避免摘要游标前移后吞掉尚未审核的长期记忆候选。
        $summaryProvider = $settingsRepo->getMemoryRuntimeProviderForUser($userId) ?: $provider;
        $summaryService = new ChatSummaryService($conversationRepo, $messageRepo, new ChatAIClient($summaryProvider), $summaryChunkRepo);
        $summaryService->maybeSummarize($conversationId, $userId, $settings);
    } catch (Throwable $summaryError) {
        AppLogger::warning('CHAT_SUMMARY_FAILED', ['message' => $summaryError->getMessage(), 'conversation_id' => $conversationId, 'user_id' => $userId]);
    }
    exit;
} catch (Throwable $e) {
    AppLogger::error('CHAT_STREAM_FAILED', [
        'message' => $e->getMessage(),
        'conversation_id' => $conversationId,
        'user_id' => $userId,
        'run_id' => $runId,
        'assistant_message_id' => is_array($assistantMessage) ? (int)($assistantMessage['id'] ?? 0) : 0,
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    if ($runId !== '') {
        try {
            $runRepo->markStatus($runId, $userId, 'failed');
        } catch (Throwable $ignored) {
        }
    }
    if (!$streamStarted && is_array($assistantMessage) && !empty($assistantMessage['id'])) {
        try {
            $metadata = is_array($assistantMessage['metadata'] ?? null) ? $assistantMessage['metadata'] : [];
            $metadata['error'] = ['code' => 'SERVER_ERROR'];
            $messageRepo->updateAssistant((int)$assistantMessage['id'], $userId, (string)($assistantMessage['content'] ?? ''), 'failed', (string)($assistantMessage['reasoning_content'] ?? ''), $metadata);
        } catch (Throwable $ignored) {
        }
    }
    if ($streamStarted) {
        chatSendEvent('error', ['code' => 'SERVER_ERROR', 'message' => '聊天失败，请稍后重试']);
        exit;
    }
    Response::error('SERVER_ERROR', '聊天失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

function sanitizeImageOptions(array $raw, array $providerCaps): array {
    if (empty($providerCaps['output']['image'])) {
        return [];
    }
    $out = [];
    if (isset($raw['size']) && is_string($raw['size'])) {
        $size = trim($raw['size']);
        // 宽度x高度 数字格式即可，避免注入；中转站尺寸表很多种，不限定枚举
        if ($size !== '' && preg_match('/^\d{3,5}x\d{3,5}$/', $size) === 1) {
            $out['size'] = $size;
        }
    }
    if (isset($raw['n'])) {
        $n = (int)$raw['n'];
        if ($n >= 1 && $n <= 8) {
            $out['n'] = $n;
        }
    }
    if (isset($raw['quality']) && is_string($raw['quality'])) {
        $q = trim($raw['quality']);
        if ($q !== '' && in_array($q, ['standard', 'hd', 'high', 'medium', 'low', 'auto'], true)) {
            $out['quality'] = $q;
        }
    }
    return $out;
}

/**
 * 校验、规整前端上传的附件数组。每个附件应有 kind / name / mime / size，
 * 图片必须是 data:image/* base64 URL，文件必须有 text_excerpt。
 *
 * 校验规则（保守上限，超出的会报 400）：
 *  - 每条会话最多 6 个附件
 *  - 单张图片 base64 上限约 5.5MB（≈ 4MB 原图）
 *  - 单个文件文本摘录上限 200KB
 *  - 总 JSON 包上限 12MB
 *  - 模型不支持视觉时，图片附件直接拒绝；不支持文件输入时，文件附件直接拒绝
 */
function sanitizeAttachments(array $rawAttachments, array $providerCaps, bool $allowImageForTool = false): array {
    if (empty($rawAttachments)) {
        return [];
    }
    if (count($rawAttachments) > 6) {
        Response::error('VALIDATION_FAILED', '一次最多上传 6 个附件', 400);
        exit;
    }
    $allowImage = !empty($providerCaps['input']['image']);
    $allowFile = !empty($providerCaps['input']['file_text']);
    $maxImageInput = (int)($providerCaps['limits']['max_image_input'] ?? 0);
    $maxImageSizeBytes = ((int)($providerCaps['limits']['max_image_size_mb'] ?? 0)) * 1024 * 1024;

    $imageCount = 0;
    $totalBytes = 0;
    $clean = [];
    foreach ($rawAttachments as $att) {
        if (!is_array($att)) {
            continue;
        }
        $kind = (string)($att['kind'] ?? '');
        $name = trim((string)($att['name'] ?? ''));
        $mime = trim((string)($att['mime'] ?? ''));
        $size = (int)($att['size'] ?? 0);
        if ($name === '' || !in_array($kind, ['image', 'file'], true)) {
            continue;
        }
        $name = mb_substr($name, 0, 200);
        if ($kind === 'image') {
            if (!$allowImage && !$allowImageForTool) {
                Response::error('FEATURE_NOT_AVAILABLE', '当前模型不支持图片输入。请切换到带 👁 视觉的模型。', 400);
                exit;
            }
            $dataUrl = (string)($att['data_url'] ?? '');
            if (strpos($dataUrl, 'data:image/') !== 0) {
                Response::error('VALIDATION_FAILED', '图片附件格式无效', 400);
                exit;
            }
            $imageCount++;
            if ($maxImageInput > 0 && $imageCount > $maxImageInput) {
                Response::error('VALIDATION_FAILED', '当前模型最多支持 ' . $maxImageInput . ' 张图片', 400);
                exit;
            }
            $bytesEst = (int)(strlen($dataUrl) * 0.75);
            if ($bytesEst > 5500000) {
                Response::error('VALIDATION_FAILED', '图片「' . $name . '」过大，建议压缩后重传', 400);
                exit;
            }
            if ($maxImageSizeBytes > 0 && $bytesEst > $maxImageSizeBytes) {
                Response::error('VALIDATION_FAILED', '图片「' . $name . '」超过模型允许的 ' . round($maxImageSizeBytes / 1024 / 1024) . 'MB 上限', 400);
                exit;
            }
            $totalBytes += strlen($dataUrl);
            $cleanAttachment = [
                'kind' => 'image',
                'name' => $name,
                'mime' => $mime !== '' ? $mime : 'image/png',
                'size' => $size,
                'data_url' => $dataUrl,
            ];
            if (!$allowImage && $allowImageForTool) {
                $cleanAttachment['tool_only'] = true;
            }
            $clean[] = $cleanAttachment;
        } else { // file
            if (!$allowFile) {
                Response::error('FEATURE_NOT_AVAILABLE', '当前模型不支持文件输入。请切换到带 📎 文件解析的模型。', 400);
                exit;
            }
            $textExcerpt = (string)($att['text_excerpt'] ?? '');
            if ($textExcerpt === '') {
                Response::error('VALIDATION_FAILED', '文件「' . $name . '」内容为空，无法解析', 400);
                exit;
            }
            // 后端再裁一次，前端可能没裁干净
            if (function_exists('mb_substr')) {
                $textExcerpt = mb_substr($textExcerpt, 0, 100000);
            } else {
                $textExcerpt = substr($textExcerpt, 0, 100000);
            }
            $totalBytes += strlen($textExcerpt);
            $clean[] = [
                'kind' => 'file',
                'name' => $name,
                'mime' => $mime,
                'size' => $size,
                'text_excerpt' => $textExcerpt,
            ];
        }
    }
    if ($totalBytes > 12 * 1024 * 1024) {
        Response::error('VALIDATION_FAILED', '附件总大小超出 12MB 上限', 400);
        exit;
    }
    return $clean;
}

function chatFilterAttachmentsForModel(array $attachments, array $providerCaps): array {
    if (empty($attachments)) {
        return [];
    }
    $allowImage = !empty($providerCaps['input']['image']);
    $allowFile = !empty($providerCaps['input']['file_text']);
    $out = [];
    foreach ($attachments as $attachment) {
        if (!is_array($attachment)) {
            continue;
        }
        $kind = (string)($attachment['kind'] ?? '');
        if ($kind === 'image') {
            if ($allowImage && empty($attachment['tool_only'])) {
                $out[] = $attachment;
            }
            continue;
        }
        if ($kind === 'file') {
            if ($allowFile) {
                $out[] = $attachment;
            }
            continue;
        }
    }
    return $out;
}

function sanitizeReferences(array $rawReferences): array {
    $out = ['messages' => [], 'images' => []];
    foreach ($rawReferences as $ref) {
        if (!is_array($ref)) {
            continue;
        }
        $type = (string)($ref['type'] ?? '');
        $id = (int)($ref['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        if ($type === 'message' && count($out['messages']) < 6) {
            $out['messages'][] = $id;
        } elseif ($type === 'image' && count($out['images']) < 6) {
            $out['images'][] = $id;
        }
    }
    $out['messages'] = array_values(array_unique($out['messages']));
    $out['images'] = array_values(array_unique($out['images']));
    return $out;
}

function hasResolvedReferences(array $references): bool {
    return !empty($references['messages']) || !empty($references['images']);
}

function resolveReferences(array $references, ChatMessageRepository $messageRepo, ChatImageStorageService $imageStorage, int $userId, int $conversationId, string $content, array $providerCaps, string $requestNow = '', bool $allowImageForTool = false): array {
    $resolved = [
        'references' => ['messages' => [], 'images' => []],
        'message_context' => [],
        'model_attachments' => [],
    ];

    if (!empty($references['messages'])) {
        $messages = $messageRepo->findManyForUser($references['messages'], $userId);
        foreach ($messages as $message) {
            if ((int)($message['conversation_id'] ?? 0) !== $conversationId) {
                continue;
            }
            $text = trim((string)($message['content'] ?? ''));
            if ($text === '') {
                continue;
            }
            $role = (string)($message['role'] ?? '');
            $label = $role === 'assistant' ? '助手消息' : '用户消息';
            $messageTime = ChatContextTime::formatTimestampWithRelative((string)($message['created_at'] ?? ''), $requestNow);
            $timeLine = $messageTime !== '' ? "消息时间：{$messageTime}\n" : '';
            $resolved['message_context'][] = $label . ' #' . (int)$message['id'] . "：\n" . $timeLine . mb_substr($text, 0, 3000);
            $resolved['references']['messages'][] = [
                'id' => (int)$message['id'],
                'role' => $role,
                'preview' => mb_substr($text, 0, 120),
            ];
        }
    }

    $imageIds = $references['images'] ?? [];
    if (empty($imageIds) && shouldAutoReferenceRecentImage($content)) {
        $recent = $imageStorage->findRecentAssetsForConversation($userId, $conversationId, 1);
        foreach ($recent as $asset) {
            $imageIds[] = (int)$asset['id'];
        }
    }

    if (!empty($imageIds)) {
        $providerAllowsImage = !empty($providerCaps['input']['image']);
        if (!$providerAllowsImage && !$allowImageForTool) {
            Response::error('FEATURE_NOT_AVAILABLE', '当前模型不支持图片输入，无法引用历史图片。请切换到带 👁 视觉的模型。', 400);
            exit;
        }
        $maxImageInput = $providerAllowsImage ? max(1, (int)($providerCaps['limits']['max_image_input'] ?? 6)) : 6;
        $assets = $imageStorage->findAssetsForUser(array_slice(array_values(array_unique($imageIds)), 0, $maxImageInput), $userId);
        foreach ($assets as $asset) {
            if ((int)($asset['conversation_id'] ?? 0) !== $conversationId) {
                continue;
            }
            try {
                if ($providerAllowsImage) {
                    $resolved['model_attachments'][] = $imageStorage->modelAttachmentFromAsset($asset);
                }
                $resolved['references']['images'][] = [
                    'id' => (int)$asset['id'],
                    'message_id' => (int)($asset['message_id'] ?? 0),
                    'url' => $imageStorage->assetUrl((int)$asset['id']),
                    'name' => basename((string)$asset['relative_path']),
                    'mime' => (string)($asset['mime'] ?? 'image/png'),
                    'width' => max(0, (int)($asset['width'] ?? 0)),
                    'height' => max(0, (int)($asset['height'] ?? 0)),
                ];
                $imageTime = ChatContextTime::formatTimestampWithRelative((string)($asset['created_at'] ?? ''), $requestNow);
                $resolved['message_context'][] = 'Referenced image asset #' . (int)$asset['id']
                    . ($imageTime !== '' ? "\nTime: " . $imageTime : '')
                    . "\nName: " . basename((string)$asset['relative_path'])
                    . "\nSize: " . max(0, (int)($asset['width'] ?? 0)) . 'x' . max(0, (int)($asset['height'] ?? 0))
                    . ($providerAllowsImage
                        ? "\nThe current chat model can see this referenced image directly. For image understanding questions, answer from the visible image input instead of calling analyze_image."
                        : "\nFor image understanding questions, pass source_image_id=" . (int)$asset['id'] . " to analyze_image.")
                    . "\nFor image editing, restyling, image-to-image generation, adding/removing visual elements, changing background/color/style, or any request that expects a new image output, do not call analyze_image first. Call edit_image or generate_image with source_image_id=" . (int)$asset['id'] . " so the image bytes go directly to the image model."
                    . "\nThe image bytes are available to image tools; do not replace the source image with an analysis summary.";
            } catch (Throwable $e) {
                AppLogger::warning('CHAT_REFERENCE_IMAGE_FAILED', ['message' => $e->getMessage(), 'asset_id' => (int)$asset['id'], 'user_id' => $userId]);
            }
        }
    }

    return $resolved;
}

function shouldAutoReferenceRecentImage(string $content): bool {
    $text = trim($content);
    if ($text === '') {
        return false;
    }
    return (bool)preg_match('/(刚才|上一张|上张|那张|这张|前面|之前).{0,12}(图|图片|照片|画面|生成图|海报)/u', $text);
}

function chatBuildRecentImageContext(ChatImageStorageService $imageStorage, int $userId, int $conversationId, bool $enabled, bool $mainModelHasVisibleImages = false): string {
    if (!$enabled) {
        return '';
    }
    try {
        $assets = $imageStorage->findRecentAssetsForConversation($userId, $conversationId, 6);
    } catch (Throwable $e) {
        return '';
    }
    if (empty($assets)) {
        return '';
    }
    $lines = [
        'Recent image context for this conversation. Use these image assets when the user refers to "the previous image", "that one", asks about an image, or asks to edit/generate based on an image.',
        $mainModelHasVisibleImages
            ? 'The current chat model already receives the visible current/referenced image bytes. For image understanding of those visible images, answer directly. For editing, restyling, image-to-image generation, adding/removing elements, changing background/color/style, or any request that expects a new image output, call edit_image or generate_image with the matching source_image_id and do not call analyze_image first.'
            : 'Use analyze_image only for image understanding questions. For editing, restyling, image-to-image generation, adding/removing elements, changing background/color/style, or any request that expects a new image output, call edit_image or generate_image with the matching source_image_id and do not call analyze_image first.',
    ];
    foreach ($assets as $index => $asset) {
        if (!is_array($asset)) {
            continue;
        }
        $id = (int)($asset['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $metadata = json_decode((string)($asset['metadata'] ?? '{}'), true);
        $metadata = is_array($metadata) ? $metadata : [];
        $createdAt = ChatContextTime::formatTimestampWithRelative((string)($asset['created_at'] ?? ''), app_now());
        $parentId = (int)($metadata['parent_asset_id'] ?? 0);
        $source = trim((string)($asset['source'] ?? ''));
        $name = trim((string)($asset['original_name'] ?? ($asset['relative_path'] ?? '')));
        $size = trim((string)($asset['mime'] ?? 'image/png')) . ', ' . max(0, (int)($asset['width'] ?? 0)) . 'x' . max(0, (int)($asset['height'] ?? 0));
        $prompt = trim((string)($asset['revised_prompt'] ?? ($metadata['prompt'] ?? '')));
        $line = sprintf(
            '%d. image_id=%d; time=%s; source=%s; name=%s; size=%s%s',
            $index + 1,
            $id,
            $createdAt !== '' ? $createdAt : 'unknown',
            $source !== '' ? $source : 'unknown',
            $name !== '' ? $name : 'unknown',
            $size,
            $parentId > 0 ? '; parent_image_id=' . $parentId : ''
        );
        if ($prompt !== '') {
            $line .= '; prompt=' . chatTraceLimit($prompt, 240);
        }
        $lines[] = $line;
    }
    return count($lines) > 1 ? implode("\n", $lines) : '';
}

function chatImageAssetIdsFromMessage(array $message): array {
    $attachments = is_array($message['attachments'] ?? null) ? $message['attachments'] : [];
    $ids = [];
    foreach ($attachments as $attachment) {
        if (!is_array($attachment) || ($attachment['kind'] ?? '') !== 'image') {
            continue;
        }
        $id = (int)($attachment['asset_id'] ?? 0);
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    return array_values(array_unique($ids));
}

function chatReferencedImageAssetIdsFromMessage(array $message): array {
    $metadata = is_array($message['metadata'] ?? null) ? $message['metadata'] : [];
    $references = is_array($metadata['references'] ?? null) ? $metadata['references'] : [];
    $images = is_array($references['images'] ?? null) ? $references['images'] : [];
    $ids = [];
    foreach ($images as $image) {
        if (!is_array($image)) {
            continue;
        }
        $id = (int)($image['id'] ?? 0);
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    return array_values(array_unique($ids));
}

function chatBuildCurrentUploadedImageToolContext(array $message, array $providerCaps, bool $enabled): string {
    if (!$enabled) {
        return '';
    }
    $attachments = is_array($message['attachments'] ?? null) ? $message['attachments'] : [];
    $images = [];
    foreach ($attachments as $attachment) {
        if (!is_array($attachment) || ($attachment['kind'] ?? '') !== 'image') {
            continue;
        }
        $id = (int)($attachment['asset_id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $images[] = [
            'id' => $id,
            'name' => trim((string)($attachment['name'] ?? ('image-' . $id))),
            'mime' => trim((string)($attachment['mime'] ?? 'image/png')),
            'width' => max(0, (int)($attachment['width'] ?? 0)),
            'height' => max(0, (int)($attachment['height'] ?? 0)),
        ];
    }
    if (empty($images)) {
        return '';
    }

    $providerCanSeeImages = !empty($providerCaps['input']['image']);
    $lines = [
        'Current-turn image tool context.',
        $providerCanSeeImages
            ? 'The current chat model may also receive these image attachments, and image tools can use the same assets.'
            : 'The current chat model cannot see the uploaded image bytes in this turn. The image bytes are available only to image tools.',
        $providerCanSeeImages
            ? 'When the user asks what is in the image, asks for visual critique, comparison, OCR-like reading, or other image understanding, answer directly from the visible image input instead of calling analyze_image.'
            : 'When the user asks what is in the image, asks for visual critique, comparison, OCR-like reading, or other image understanding, call analyze_image and pass the matching source_image_id.',
        'When the user asks to edit, restyle, redraw based on, make a second version of, add/remove elements, change the background/color/style, or says "like this image" / "像图里那样" about the current upload, do not call analyze_image first. Call edit_image or generate_image with the matching source_image_id so the image bytes go directly to the image model. Do not replace the source image with an analysis summary.',
    ];
    foreach ($images as $index => $image) {
        $lines[] = sprintf(
            '%d. current_uploaded_image source_image_id=%d; name=%s; size=%dx%d; mime=%s',
            $index + 1,
            $image['id'],
            $image['name'] !== '' ? $image['name'] : ('image-' . $image['id']),
            $image['width'],
            $image['height'],
            $image['mime'] !== '' ? $image['mime'] : 'image/png'
        );
    }
    return implode("\n", $lines);
}

function chatHasImageAttachments(array $attachments): bool {
    foreach ($attachments as $attachment) {
        if (is_array($attachment) && ($attachment['kind'] ?? '') === 'image') {
            return true;
        }
    }
    return false;
}

function chatHadImageToolStep(array $toolSteps): bool {
    foreach ($toolSteps as $step) {
        if (!is_array($step)) {
            continue;
        }
        if (in_array((string)($step['tool_name'] ?? ''), ['generate_image', 'edit_image'], true)) {
            return true;
        }
    }
    return false;
}

function chatCleanAgentToolProtocolReply(string $reply, array $toolSteps): string {
    if (empty($toolSteps) || trim($reply) === '') {
        return $reply;
    }
    $clean = str_replace(["\r\n", "\r"], "\n", $reply);
    $clean = preg_replace_callback('/```([a-z0-9_-]*)\s*([\s\S]*?)```/i', static function (array $match): string {
        $body = trim((string)($match[2] ?? ''));
        return chatLooksLikeAgentToolProtocolPayload($body) ? '' : (string)$match[0];
    }, $clean) ?? $clean;

    $blocks = preg_split('/\n{2,}/', trim($clean)) ?: [];
    $kept = [];
    foreach ($blocks as $block) {
        $block = trim($block);
        if ($block === '') {
            continue;
        }
        if (chatLooksLikeAgentToolProtocolPayload($block)) {
            continue;
        }
        $lines = preg_split('/\n+/', $block) ?: [];
        $filtered = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || chatLooksLikeAgentToolProtocolPayload($line)) {
                continue;
            }
            $filtered[] = $line;
        }
        $block = trim(implode("\n", $filtered));
        if ($block !== '') {
            $kept[] = $block;
        }
    }
    $clean = trim(implode("\n\n", $kept));
    if ($clean !== '') {
        return $clean;
    }
    return '工具调用已停止，但模型没有返回可展示的自然语言内容。';
}

function chatLooksLikeAgentToolProtocolPayload(string $text): bool {
    $text = trim($text);
    if ($text === '') {
        return false;
    }
    $decoded = json_decode($text, true);
    if (is_array($decoded)) {
        $keys = array_change_key_case(array_fill_keys(array_keys($decoded), true), CASE_LOWER);
        if (isset($keys['tool_calls']) || isset($keys['function_call']) || isset($keys['tool_call_id'])) {
            return true;
        }
        if ((isset($keys['name']) || isset($keys['tool_name'])) && (isset($keys['arguments']) || isset($keys['parameters']))) {
            return true;
        }
    }
    if (preg_match('/(\|\s*DSML\s*\||<\s*tool_calls?\b|<\/\s*tool_calls?\s*>|<\s*invoke\b|<\/\s*invoke\s*>|<\s*function_call\b|<\/\s*function_call\s*>)/i', $text)) {
        return true;
    }
    if (preg_match('/\b(tool_calls?|function_call|tool_call_id|invoke\s+name|parameter\s+name)\b/i', $text)
        && preg_match('/\b(arguments?|parameters?|web_search|fetch_url|analyze_image|generate_image|edit_image|create_docx|create_xlsx|create_pptx)\b/i', $text)) {
        return true;
    }
    return false;
}

function chatCleanImageToolReply(string $reply, array $attachments, array $toolSteps = []): string {
    $hasImage = chatHasImageAttachments($attachments);
    if (!$hasImage && !chatHadImageToolStep($toolSteps)) {
        return $reply;
    }
    $clean = str_replace(["\r\n", "\r"], "\n", $reply);
    $clean = preg_replace_callback('/```([a-z0-9_-]*)\s*([\s\S]*?)```/i', static function (array $match): string {
        $body = trim((string)($match[2] ?? ''));
        return chatLooksLikeImageInternalPayload($body) ? '' : (string)$match[0];
    }, $clean) ?? $clean;

    $blocks = preg_split('/\n{2,}/', trim($clean)) ?: [];
    $kept = [];
    foreach ($blocks as $block) {
        $block = trim($block);
        if ($block === '') {
            continue;
        }
        if (chatLooksLikeImageInternalPayload($block)) {
            continue;
        }
        $lines = preg_split('/\n+/', $block) ?: [];
        $filteredLines = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || chatLooksLikeImageInternalPayload($line) || chatLooksLikeImageToolArgumentLine($line)) {
                continue;
            }
            $filteredLines[] = $line;
        }
        $block = trim(implode("\n", $filteredLines));
        if ($block !== '') {
            $kept[] = $block;
        }
    }
    $clean = trim(implode("\n\n", $kept));
    if ($clean !== '') {
        return $clean;
    }
    if (!$hasImage) {
        return chatImageToolFailureFallback($toolSteps);
    }
    foreach ($toolSteps as $step) {
        if (is_array($step) && (string)($step['tool_name'] ?? '') === 'edit_image' && (string)($step['status'] ?? '') === 'completed') {
            return '图片已修改。';
        }
    }
    return '图片已生成。';
}

function chatLooksLikeImageInternalPayload(string $text): bool {
    $text = trim($text);
    if ($text === '') {
        return false;
    }
    if (chatLooksLikeImageToolArgsJson($text)) {
        return true;
    }
    if (preg_match('/\b(analyze_image|generate_image|edit_image|image_analysis|image_generation|image_edit)\s*\(/i', $text)) {
        return true;
    }
    if (preg_match('/\b(tool_calls?|function_call|arguments?|parameters?|payload)\b\s*[:=]/i', $text)
        && preg_match('/\b(analyze_image|generate_image|edit_image|question|prompt|instruction|source_image_id|image_id|size|quality)\b/i', $text)) {
        return true;
    }
    if (preg_match('/(工具调用|调用工具|参数|提示词|指令|源图片|图片编号|尺寸|质量|张数)\s*[：:]/u', $text)
        && preg_match('/\b(generate_image|edit_image|prompt|instruction|image|图片)\b/iu', $text)) {
        return true;
    }
    if (preg_match('/^<([a-z][a-z0-9_-]*)\b[^>]*>[\s\S]*<\/\1>$/i', $text)) {
        return chatLooksLikeImageToolMarkup($text);
    }
    if (preg_match('/<(file|file_gen|file_image|parameters?|question|prompt|instruction|image|image_analysis|image_generation|image_edit|tool|tool_call|function_call|arguments?|payload|attachment|metadata)\b/i', $text)
        && preg_match('/<\/(file|file_gen|file_image|parameters?|question|prompt|instruction|image|image_analysis|image_generation|image_edit|tool|tool_call|function_call|arguments?|payload|attachment|metadata)>/i', $text)) {
        return true;
    }
    $lines = array_values(array_filter(array_map('trim', preg_split('/\n+/', $text) ?: []), static fn(string $line): bool => $line !== ''));
    if (empty($lines)) {
        return false;
    }
    $argumentLines = 0;
    foreach ($lines as $line) {
        if (chatLooksLikeImageToolArgumentLine($line)) {
            $argumentLines++;
        }
    }
    return $argumentLines > 0 && $argumentLines >= max(1, (int)ceil(count($lines) * 0.6));
}

function chatLooksLikeImageToolMarkup(string $text): bool {
    $tagHits = preg_match_all('/<\/?([a-z][a-z0-9_-]*)\b[^>]*>/i', $text, $matches);
    if (!$tagHits || empty($matches[1])) {
        return false;
    }
    $internal = [
        'file' => true,
        'file_gen' => true,
        'file_image' => true,
        'file_type' => true,
        'parameters' => true,
        'parameter' => true,
        'question' => true,
        'prompt' => true,
        'instruction' => true,
        'image' => true,
        'image_analysis' => true,
        'image_generation' => true,
        'tool' => true,
        'tool_call' => true,
        'function_call' => true,
        'arguments' => true,
        'argument' => true,
        'payload' => true,
        'attachment' => true,
        'metadata' => true,
    ];
    $hits = 0;
    foreach ($matches[1] as $tag) {
        $tag = strtolower((string)$tag);
        if (isset($internal[$tag])) {
            $hits++;
        }
    }
    if ($hits > 0) {
        return true;
    }
    return preg_match('/\b(question|prompt|instruction|source_image_id|image_id|size|quality|model|image|arguments?|parameters?|payload)\b\s*[:=]/i', strip_tags($text)) === 1;
}

function chatLooksLikeImageToolArgumentLine(string $line): bool {
    $line = trim($line);
    if ($line === '') {
        return false;
    }
    if (preg_match('/^[-*]?\s*[\'"]?(question|prompt|instruction|source_image_id|image_id|size|quality|n|count|model|file_type|type|tool|tool_name|name|arguments?|parameters?|payload)[\'"]?\s*[:=]/iu', $line)) {
        return true;
    }
    if (preg_match('/^[-*]?\s*[\'"]?(question|prompt|instruction|source_image_id|image_id|size|quality|n|count|model|file_type|type|tool|tool_name|name|arguments?|parameters?|payload)[\'"]?\s*=>/iu', $line)) {
        return true;
    }
    if (preg_match('/^[-*]?\s*(提示词|指令|源图片|图片编号|尺寸|比例|质量|张数|模型|工具|参数)\s*[：:=]/u', $line)) {
        return true;
    }
    if (preg_match('/^<\/?(file|file_gen|file_image|parameters?|question|prompt|instruction|image|image_analysis|image_generation|image_edit|tool|tool_call|function_call|arguments?|payload|attachment|metadata)\b[^>]*>$/i', $line)) {
        return true;
    }
    if (preg_match('/\b(analyze_image|generate_image|edit_image|image_analysis|image_generation|image_edit)\b/i', $line)
        && preg_match('/\b(question|prompt|instruction|arguments?|parameters?|payload|image)\b/i', $line)) {
        return true;
    }
    return false;
}

function chatImageToolFailureFallback(array $toolSteps): string {
    $lastError = '';
    foreach ($toolSteps as $step) {
        if (!is_array($step) || !in_array((string)($step['tool_name'] ?? ''), ['generate_image', 'edit_image'], true)) {
            continue;
        }
        if ((string)($step['status'] ?? '') !== 'completed') {
            $lastError = trim((string)($step['summary'] ?? ''));
        }
    }
    if ($lastError !== '') {
        return '图片生成失败：' . chatTraceLimit($lastError, 180);
    }
    return '图片生成失败，图像模型没有返回可保存的图片。';
}

function chatLooksLikeImageToolArgsJson(string $text): bool {
    $text = trim($text);
    if ($text === '' || !in_array($text[0], ['{', '['], true)) {
        return false;
    }
    $data = json_decode($text, true);
    if (!is_array($data)) {
        return false;
    }
    if (chatJsonLooksLikeImageInternalPayload($data)) {
        return true;
    }
    $keys = array_map('strval', array_keys($data));
    if (empty($keys)) {
        return false;
    }
    $allowed = [
        'prompt' => true,
        'question' => true,
        'instruction' => true,
        'source_image_id' => true,
        'size' => true,
        'quality' => true,
        'n' => true,
        'count' => true,
        'model' => true,
    ];
    $hasImageArg = false;
    foreach ($keys as $key) {
        if (!isset($allowed[$key])) {
            return false;
        }
        if (in_array($key, ['prompt', 'question', 'instruction', 'source_image_id'], true)) {
            $hasImageArg = true;
        }
    }
    return $hasImageArg;
}

function chatJsonLooksLikeImageInternalPayload($value, int $depth = 0): bool {
    if ($depth > 6 || !is_array($value)) {
        return false;
    }
    $toolMarkers = [
        'generate_image' => true,
        'analyze_image' => true,
        'edit_image' => true,
        'image_analysis' => true,
        'image_generation' => true,
        'image_edit' => true,
        'images/generations' => true,
        'images/edits' => true,
    ];
    $wrapperKeys = [
        'tool' => true,
        'tool_name' => true,
        'name' => true,
        'function' => true,
        'function_call' => true,
        'tool_call' => true,
        'tool_calls' => true,
        'arguments' => true,
        'parameters' => true,
        'payload' => true,
        'input' => true,
        'options' => true,
    ];
    $imageArgKeys = [
        'prompt' => true,
        'instruction' => true,
        'source_image_id' => true,
        'image_id' => true,
        'image' => true,
        'images' => true,
        'size' => true,
        'quality' => true,
        'n' => true,
        'count' => true,
        'model' => true,
    ];
    $hasWrapper = false;
    $hasImageArg = false;
    $hasToolMarker = false;
    foreach ($value as $key => $item) {
        $key = strtolower((string)$key);
        if (isset($wrapperKeys[$key])) {
            $hasWrapper = true;
        }
        if (isset($imageArgKeys[$key])) {
            $hasImageArg = true;
        }
        if (isset($wrapperKeys[$key]) && is_array($item) && chatJsonContainsImageToolArg($item, $depth + 1)) {
            return true;
        }
        if (isset($wrapperKeys[$key]) && is_string($item)) {
            $decoded = json_decode(trim($item), true);
            if (is_array($decoded) && chatJsonContainsImageToolArg($decoded, $depth + 1)) {
                return true;
            }
        }
        if (is_string($item)) {
            $needle = strtolower($item);
            foreach ($toolMarkers as $marker => $_) {
                if (strpos($needle, $marker) !== false) {
                    $hasToolMarker = true;
                    break;
                }
            }
        }
        if (is_array($item) && chatJsonLooksLikeImageInternalPayload($item, $depth + 1)) {
            return true;
        }
    }
    if ($hasToolMarker && ($hasImageArg || $hasWrapper)) {
        return true;
    }
    if ($hasImageArg && $depth > 0 && chatJsonOnlyHasImageToolishKeys($value)) {
        return true;
    }
    return $hasWrapper && $hasImageArg && $depth > 0;
}

function chatJsonOnlyHasImageToolishKeys(array $value): bool {
    $allowed = [
        'prompt' => true,
        'instruction' => true,
        'source_image_id' => true,
        'image_id' => true,
        'image' => true,
        'images' => true,
        'size' => true,
        'quality' => true,
        'n' => true,
        'count' => true,
        'model' => true,
        'type' => true,
        'tool' => true,
        'tool_name' => true,
        'name' => true,
    ];
    foreach (array_keys($value) as $key) {
        if (is_int($key) || ctype_digit((string)$key)) {
            continue;
        }
        if (!isset($allowed[strtolower((string)$key)])) {
            return false;
        }
    }
    return true;
}

function chatJsonContainsImageToolArg($value, int $depth = 0): bool {
    if ($depth > 6 || !is_array($value)) {
        return false;
    }
    $imageArgKeys = [
        'prompt' => true,
        'instruction' => true,
        'source_image_id' => true,
        'image_id' => true,
        'image' => true,
        'images' => true,
        'size' => true,
        'quality' => true,
        'n' => true,
        'count' => true,
        'model' => true,
    ];
    foreach ($value as $key => $item) {
        if (isset($imageArgKeys[strtolower((string)$key)])) {
            return true;
        }
        if (is_array($item) && chatJsonContainsImageToolArg($item, $depth + 1)) {
            return true;
        }
    }
    return false;
}

function chatBuildGenerationMetadata(array $provider, bool $reasoningEnabled, bool $reasoningStatusOnly, string $mode): array {
    $effort = trim((string)($provider['reasoning_effort'] ?? ''));
    $baseUrl = (string)($provider['base_url'] ?? '');
    $basePath = strtolower((string)(parse_url($baseUrl, PHP_URL_PATH) ?: ''));
    $endpointUrl = ChatProviderEndpointResolver::resolveUrl($provider);
    $endpointPath = strtolower((string)(parse_url($endpointUrl, PHP_URL_PATH) ?: ''));
    $extraParams = is_array($provider['extra_params'] ?? null) ? $provider['extra_params'] : [];
    return [
        'mode' => $mode,
        'provider_id' => (int)($provider['id'] ?? 0),
        'provider_name' => (string)($provider['name'] ?? ''),
        'provider_type' => (string)($provider['provider_type'] ?? ''),
        'model' => (string)($provider['model'] ?? ''),
        'base_url_host' => parse_url($baseUrl, PHP_URL_HOST) ?: '',
        'base_url_path' => $basePath,
        'endpoint_path' => (string)($provider['endpoint_path'] ?? ''),
        'endpoint_url_path' => $endpointPath,
        'uses_responses_api' => preg_match('#/responses/?$#', $endpointPath) === 1 || stripos((string)($provider['provider_type'] ?? ''), 'responses') !== false,
        'reasoning_enabled' => $reasoningEnabled,
        'reasoning_status_only' => $reasoningStatusOnly,
        'reasoning_effort' => $effort,
        'request_reasoning_effort' => ($reasoningEnabled && $effort !== '' && strcasecmp($effort, 'none') !== 0) ? $effort : '',
        'extra_has_thinking' => array_key_exists('thinking', $extraParams),
        'reasoning_context_flattened' => false,
        'reasoning_observed' => false,
        'reasoning_chars' => 0,
        'result_status' => '',
    ];
}

function chatBuildAssistantBaseMetadata(array $runMetadata, bool $reasoningStatusOnly, string $reasoningStatus): array {
    return [
        'provider' => [
            'provider_type' => $runMetadata['provider_type'] ?? '',
            'model' => $runMetadata['model'] ?? '',
            'provider_id' => (int)($runMetadata['provider_id'] ?? 0),
            'provider_name' => $runMetadata['provider_name'] ?? '',
        ],
        'request' => $runMetadata,
        'reasoning_status_only' => $reasoningStatusOnly,
        'reasoning_status' => $reasoningStatusOnly ? $reasoningStatus : '',
    ];
}

function chatTextLength(string $text): int {
    return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
}

function chatRunAgentTimeContext(ChatLocalToolExecutor $executor, ChatAgentRunRepository $agentRunRepo, ChatToolRunRepository $toolRunRepo, ChatMessageRepository $messageRepo, array $input): array {
    $conversationId = (int)($input['conversation_id'] ?? 0);
    $assistantMessageId = (int)($input['assistant_message_id'] ?? 0);
    $generationRunId = (string)($input['generation_run_id'] ?? '');
    $userId = (int)($input['user_id'] ?? 0);
    if ($conversationId <= 0 || $assistantMessageId <= 0 || $userId <= 0) {
        return ['agent_run' => null, 'steps' => [], 'context_message' => ''];
    }
    $tool = [
        'name' => 'get_current_time',
        'title' => 'Current time',
        'executor_type' => 'local',
    ];
    $arguments = ['timezone' => 'Asia/Shanghai'];
    $started = microtime(true);
    try {
        $result = $executor->execute($tool, $arguments, []);
    } catch (Throwable $e) {
        $result = [
            'status' => 'failed',
            'type' => 'text',
            'error_code' => 'TIME_CONTEXT_FAILED',
            'error' => $e->getMessage(),
        ];
    }
    $durationMs = (int)round((microtime(true) - $started) * 1000);
    $summary = trim((string)($result['content'] ?? ''));
    if ($summary === '' && ($result['status'] ?? '') !== 'completed') {
        $summary = trim((string)($result['error'] ?? 'Time context failed.'));
    }

    $agentRun = null;
    $toolRun = null;
    try {
        $agentRun = $agentRunRepo->create($conversationId, $userId, $assistantMessageId, $generationRunId, 'time_context', 1, 1, 5);
        $toolRun = $toolRunRepo->start((string)($agentRun['run_id'] ?? ''), $conversationId, $assistantMessageId, $userId, 'get_current_time', 'local', $arguments);
        if (($result['status'] ?? '') === 'completed') {
            $toolRun = $toolRunRepo->complete((int)($toolRun['id'] ?? 0), $userId, $result, $durationMs, $summary, 0, false, 0, 1) ?: $toolRun;
            $agentRunRepo->markStatus((string)($agentRun['run_id'] ?? ''), $userId, 'completed');
        } else {
            $toolRun = $toolRunRepo->fail((int)($toolRun['id'] ?? 0), $userId, (string)($result['error_code'] ?? 'TIME_CONTEXT_FAILED'), (string)($result['error'] ?? $summary), $durationMs, $summary, 1) ?: $toolRun;
            $agentRunRepo->markStatus((string)($agentRun['run_id'] ?? ''), $userId, 'failed', (string)($result['error_code'] ?? 'TIME_CONTEXT_FAILED'), (string)($result['error'] ?? ''));
        }
    } catch (Throwable $e) {
        chatAgentDebugLog('CHAT_AGENT_TIME_CONTEXT_RECORD_FAILED', [
            'conversation_id' => $conversationId,
            'assistant_message_id' => $assistantMessageId,
            'user_id' => $userId,
            'message' => $e->getMessage(),
        ], 'warning');
    }
    $step = [
        'tool_name' => 'get_current_time',
        'title' => 'Current time',
        'status' => (string)($result['status'] ?? 'failed'),
        'summary' => $summary,
        'arguments' => $arguments,
        'tool_run_id' => (int)($toolRun['id'] ?? 0),
        'duration_ms' => $durationMs,
        'context_chars' => chatTextLength($summary),
        'internal' => true,
        'visible' => false,
        'source' => 'time_context',
    ];
    return [
        'agent_run' => $agentRun,
        'steps' => [$step],
        'context_message' => ($result['status'] ?? '') === 'completed' ? $summary : '',
    ];
}

function chatBuildAgentTrace(array $steps, array $baseTrace = []): array {
    $trace = [];
    $toolIndex = [];
    foreach ($baseTrace as $item) {
        if (!is_array($item)) {
            continue;
        }
        if ((string)($item['type'] ?? '') === 'tool') {
            if (chatIsInternalToolStep($item)) {
                continue;
            }
            $toolName = trim((string)($item['tool_name'] ?? ''));
            if ($toolName === '') {
                continue;
            }
            $arguments = is_array($item['arguments'] ?? null) ? $item['arguments'] : [];
            $traceItem = [
                'type' => 'tool',
                'trace_id' => (string)($item['trace_id'] ?? ''),
                'tool_name' => $toolName,
                'title' => chatTraceToolTitle($toolName, (string)($item['title'] ?? '')),
                'status' => (string)($item['status'] ?? ''),
                'label' => (string)($item['label'] ?? chatTraceToolLabel($toolName, (string)($item['status'] ?? ''))),
                'detail' => (string)($item['detail'] ?? chatTraceToolDetail($toolName, $arguments)),
                'summary' => chatTraceLimit(trim(preg_replace('/\s+/u', ' ', (string)($item['summary'] ?? '')) ?: ''), 900),
                'arguments' => $arguments,
                'duration_ms' => max(0, (int)($item['duration_ms'] ?? 0)),
                'tool_run_id' => max(0, (int)($item['tool_run_id'] ?? 0)),
                'context_chars' => max(0, (int)($item['context_chars'] ?? 0)),
            ];
            $key = chatTraceToolKey($traceItem, count($trace));
            if (!isset($toolIndex[$key])) {
                $toolIndex[$key] = count($trace);
                $trace[] = $traceItem;
            } else {
                $trace[$toolIndex[$key]] = array_merge($trace[$toolIndex[$key]], $traceItem);
            }
            continue;
        }
        $text = chatTraceLimit(trim((string)($item['text'] ?? '')), 1200);
        if ($text === '') {
            continue;
        }
        $trace[] = [
            'type' => 'thought',
            'trace_id' => (string)($item['trace_id'] ?? ''),
            'phase' => (string)($item['phase'] ?? 'decision'),
            'text' => $text,
            'round' => max(1, (int)($item['round'] ?? (count($trace) + 1))),
        ];
    }

    foreach ($steps as $step) {
        if (!is_array($step) || chatIsInternalToolStep($step)) {
            continue;
        }
        $toolName = trim((string)($step['tool_name'] ?? ''));
        if ($toolName === '') {
            continue;
        }
        $arguments = is_array($step['arguments'] ?? null) ? $step['arguments'] : [];
        $traceItem = [
            'type' => 'tool',
            'trace_id' => (string)($step['trace_id'] ?? ''),
            'tool_name' => $toolName,
            'title' => chatTraceToolTitle($toolName, (string)($step['title'] ?? '')),
            'status' => (string)($step['status'] ?? ''),
            'label' => chatTraceToolLabel($toolName, (string)($step['status'] ?? '')),
            'detail' => chatTraceToolDetail($toolName, $arguments),
            'summary' => chatTraceLimit(trim(preg_replace('/\s+/u', ' ', (string)($step['summary'] ?? '')) ?: ''), 900),
            'arguments' => $arguments,
            'duration_ms' => max(0, (int)($step['duration_ms'] ?? 0)),
            'tool_run_id' => max(0, (int)($step['tool_run_id'] ?? 0)),
        ];
        $key = chatTraceToolKey($traceItem, count($trace));
        if (isset($toolIndex[$key])) {
            $trace[$toolIndex[$key]] = array_merge($trace[$toolIndex[$key]], $traceItem);
        } else {
            $toolIndex[$key] = count($trace);
            $trace[] = $traceItem;
        }
    }

    return $trace;
}

function chatAppendAgentTraceThought(array &$trace, string $traceId, string $phase, string $delta): void {
    if ($delta === '') {
        return;
    }
    foreach ($trace as $index => $item) {
        if (!is_array($item) || (string)($item['type'] ?? '') !== 'thought') {
            continue;
        }
        if ((string)($item['trace_id'] ?? '') === $traceId) {
            $trace[$index]['text'] = (string)($item['text'] ?? '') . $delta;
            return;
        }
    }
    $trace[] = [
        'type' => 'thought',
        'trace_id' => $traceId,
        'phase' => $phase,
        'text' => $delta,
        'round' => count($trace) + 1,
    ];
}

function chatTraceToolKey(array $item, int $fallbackIndex): string {
    $traceId = trim((string)($item['trace_id'] ?? ''));
    if ($traceId !== '') {
        return 'trace:' . $traceId;
    }
    $runId = (int)($item['tool_run_id'] ?? 0);
    if ($runId > 0) {
        return 'run:' . $runId;
    }
    return 'idx:' . $fallbackIndex . ':' . (string)($item['tool_name'] ?? '');
}

function chatIsInternalToolStep(array $step): bool {
    $toolName = trim((string)($step['tool_name'] ?? ''));
    return $toolName === 'get_current_time'
        || $toolName === 'agent_loop'
        || !empty($step['internal'])
        || (array_key_exists('visible', $step) && empty($step['visible']));
}

function chatTraceToolTitle(string $toolName, string $fallback): string {
    $map = [
        'web_search' => '联网搜索',
        'fetch_url' => '读取网页',
        'generate_image' => '生成图片',
        'edit_image' => '修改图片',
        'create_txt' => '生成 TXT 文件',
        'create_markdown' => '生成 Markdown 文件',
        'create_html' => '生成 HTML 文件',
        'create_docx' => '生成 Word 文件',
        'create_xlsx' => '生成 Excel 表格',
        'create_pptx' => '生成 PowerPoint',
        'agent_loop' => 'Agent Loop',
    ];
    return $map[$toolName] ?? ($fallback !== '' ? $fallback : $toolName);
}

function chatTraceToolLabel(string $toolName, string $status): string {
    if ($status === 'failed') {
        return '调用失败';
    }
    if ($status !== 'completed') {
        return '正在调用';
    }
    if ($toolName === 'web_search') {
        return '搜索网页';
    }
    if ($toolName === 'fetch_url') {
        return '读取网页';
    }
    if ($toolName === 'analyze_image') {
        return 'Analyze image';
    }
    if ($toolName === 'generate_image') {
        return '生成图片';
    }
    if ($toolName === 'edit_image') {
        return '修改图片';
    }
    if (strpos($toolName, 'create_') === 0) {
        return '生成文件';
    }
    return '调用工具';
}

function chatTraceToolDetail(string $toolName, array $arguments): string {
    if ($toolName === 'web_search') {
        $query = chatTraceLimit(trim((string)($arguments['query'] ?? '')), 180);
        $count = (int)($arguments['count'] ?? 0);
        return $query !== '' ? ('关键词：' . $query . ($count > 0 ? '；数量：' . $count : '')) : '';
    }
    if ($toolName === 'fetch_url') {
        $url = chatTraceLimit(trim((string)($arguments['url'] ?? '')), 240);
        return $url !== '' ? ('URL：' . $url) : '';
    }
    if ($toolName === 'analyze_image') {
        $question = chatTraceLimit(trim((string)($arguments['question'] ?? '')), 220);
        $imageId = (int)($arguments['source_image_id'] ?? 0);
        $parts = [];
        if ($imageId > 0) {
            $parts[] = 'Image #' . $imageId;
        }
        if ($question !== '') {
            $parts[] = 'Question: ' . $question;
        }
        return implode('; ', $parts);
    }
    if ($toolName === 'generate_image') {
        $prompt = chatTraceLimit(trim((string)($arguments['prompt'] ?? '')), 220);
        $size = chatTraceLimit(trim((string)($arguments['size'] ?? '')), 40);
        $parts = [];
        if ($prompt !== '') {
            $parts[] = '提示词：' . $prompt;
        }
        if ($size !== '') {
            $parts[] = '尺寸：' . $size;
        }
        return implode('；', $parts);
    }
    if ($toolName === 'edit_image') {
        $instruction = chatTraceLimit(trim((string)($arguments['instruction'] ?? '')), 220);
        $imageId = (int)($arguments['source_image_id'] ?? 0);
        $parts = [];
        if ($imageId > 0) {
            $parts[] = '图片 #' . $imageId;
        }
        if ($instruction !== '') {
            $parts[] = '修改：' . $instruction;
        }
        return implode('；', $parts);
    }
    if (strpos($toolName, 'create_') === 0) {
        $filename = chatTraceLimit(trim((string)($arguments['filename'] ?? '')), 180);
        $chars = (int)($arguments['content_chars'] ?? 0);
        $parts = [];
        if ($filename !== '') {
            $parts[] = '文件名：' . $filename;
        }
        if ($chars > 0) {
            $parts[] = '内容约 ' . $chars . ' 字符';
        }
        return implode('；', $parts);
    }
    return '';
}

function chatTraceLimit(string $text, int $maxChars): string {
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        return mb_strlen($text, 'UTF-8') > $maxChars ? mb_substr($text, 0, $maxChars, 'UTF-8') . '...' : $text;
    }
    return strlen($text) > $maxChars ? substr($text, 0, $maxChars) . '...' : $text;
}

function chatAgentDebugLog(string $code, array $context = [], string $level = 'info'): void {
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

function chatBuildAgentFailureReply(string $message): string {
    $message = trim($message);
    $reply = "这轮 Agent 工具调用没有成功启动。我没有完成联网搜索、读取网页或文件工具，所以不会把实时结果当作已经获取。";
    if ($message !== '') {
        $reply .= "\n\n错误详情：" . $message;
    }
    $reply .= "\n\n可以换一个确认支持原生工具调用的模型，或暂时关闭 Agent Loop 使用旧工具链。";
    return $reply;
}

function chatBuildAgentToolContextMessage(array $steps): string {
    $lines = [];
    foreach ($steps as $index => $step) {
        if (!is_array($step)) {
            continue;
        }
        if (chatIsInternalToolStep($step)) {
            continue;
        }
        $title = trim((string)($step['title'] ?? $step['tool_name'] ?? ('tool_' . ($index + 1))));
        $status = trim((string)($step['status'] ?? ''));
        $summary = trim((string)($step['summary'] ?? ''));
        if ($summary === '') {
            continue;
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr') && mb_strlen($summary, 'UTF-8') > 4000) {
            $summary = mb_substr($summary, 0, 4000, 'UTF-8') . '...';
        } elseif (!function_exists('mb_strlen') && strlen($summary) > 4000) {
            $summary = substr($summary, 0, 4000) . '...';
        }
        $lines[] = ($index + 1) . '. ' . $title . ($status !== '' ? ' [' . $status . ']' : '') . "\n" . $summary;
    }
    if (empty($lines)) {
        return '';
    }
    return "Agent tool results for this turn. Use these results when answering, but do not mention internal tool mechanics unless useful.\n\n" . implode("\n\n", $lines);
}

function chatCountRoleMessages(array $messages, string $role): int {
    $count = 0;
    foreach ($messages as $message) {
        if (is_array($message) && (string)($message['role'] ?? '') === $role) {
            $count++;
        }
    }
    return $count;
}

function chatMergeSystemMessages(array $messages): array {
    $systemBlocks = [];
    foreach ($messages as $message) {
        if (!is_array($message)) {
            continue;
        }
        if ((string)($message['role'] ?? '') === 'system') {
            $content = trim((string)($message['content'] ?? ''));
            if ($content !== '') {
                $systemBlocks[] = $content;
            }
        }
    }

    if (empty($systemBlocks)) {
        return $messages;
    }

    $merged = [];
    $inserted = false;
    foreach ($messages as $message) {
        if (!is_array($message)) {
            continue;
        }
        if ((string)($message['role'] ?? '') === 'system') {
            continue;
        }
        if (!$inserted) {
            $merged[] = ['role' => 'system', 'content' => implode("\n\n", $systemBlocks)];
            $inserted = true;
        }
        $merged[] = $message;
    }

    if (!$inserted) {
        $merged[] = ['role' => 'system', 'content' => implode("\n\n", $systemBlocks)];
    }

    return $merged;
}

function chatMaybeFlattenReasoningContext(array $messages, array $provider, bool $reasoningEnabled): array {
    if (!$reasoningEnabled || !chatShouldFlattenReasoningContext($provider)) {
        return $messages;
    }

    $lastUserIndex = -1;
    $hasAssistantHistory = false;
    foreach ($messages as $index => $message) {
        $role = (string)($message['role'] ?? '');
        if ($role === 'user') {
            $lastUserIndex = $index;
        } elseif ($role === 'assistant') {
            $hasAssistantHistory = true;
        }
    }
    if ($lastUserIndex < 0 || !$hasAssistantHistory) {
        return $messages;
    }

    $systemBlocks = [];
    $historyLines = [];
    foreach ($messages as $index => $message) {
        if (!is_array($message)) {
            continue;
        }
        $role = (string)($message['role'] ?? '');
        if ($index === $lastUserIndex) {
            continue;
        }
        if ($role === 'system') {
            $content = trim((string)($message['content'] ?? ''));
            if ($content !== '') {
                $systemBlocks[] = $content;
            }
            continue;
        }
        if (!in_array($role, ['user', 'assistant'], true)) {
            continue;
        }
        $content = trim((string)($message['content'] ?? ''));
        if ($content === '') {
            continue;
        }
        $historyLines[] = ($role === 'assistant' ? '助手' : '用户') . "：\n" . $content;
    }

    if (!empty($historyLines)) {
        $systemBlocks[] = "以下是本会话此前内容，仅用于保持上下文连续：\n\n" . implode("\n\n", $historyLines);
    }

    $flattened = [];
    if (!empty($systemBlocks)) {
        $flattened[] = ['role' => 'system', 'content' => implode("\n\n", $systemBlocks)];
    }
    $flattened[] = $messages[$lastUserIndex];
    return $flattened;
}

function chatShouldFlattenReasoningContext(array $provider): bool {
    $mode = strtolower(trim(AppConfig::get('CHAT_AI_REASONING_CONTEXT_MODE', 'auto')));
    if (in_array($mode, ['off', 'disabled', 'none', 'normal'], true)) {
        return false;
    }
    if (in_array($mode, ['flatten', 'on', 'enabled'], true)) {
        return true;
    }
    $model = strtolower((string)($provider['model'] ?? ''));
    $providerType = strtolower((string)($provider['provider_type'] ?? ''));
    $basePath = strtolower((string)(parse_url(ChatProviderEndpointResolver::resolveUrl($provider), PHP_URL_PATH) ?: ''));
    if (preg_match('#/responses/?$#', $basePath) === 1) {
        return false;
    }

    $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
    $compatMode = strtolower(trim((string)($caps['reasoning_context_mode'] ?? $caps['features']['reasoning_context_mode'] ?? '')));
    if (in_array($compatMode, ['flatten', 'on', 'enabled'], true)) {
        return true;
    }
    if (in_array($compatMode, ['off', 'disabled', 'none', 'normal'], true)) {
        return false;
    }

    if (preg_match('/(^|[\/:_-])gpt-5(\.|-|_|$)/', $model) || strpos($model, 'gpt-5.5') !== false) {
        return strpos($providerType, 'openai') !== false || $providerType === '';
    }
    return false;
}

