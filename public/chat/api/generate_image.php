<?php

/**
 * 文生图接口（OpenAI 兼容协议）。
 *
 * 请求：POST /chat/api/generate_image.php
 * 入参（JSON）：
 *   conversation_id : int      可空，0 表示新建会话
 *   provider_id     : int      必填，且 provider 的 capabilities.output.image=true
 *   prompt          : string   必填
 *   size            : string   可选，默认 1024x1024
 *   n               : int      可选，默认 1，1..4
 *   quality         : string   可选 standard/hd
 *
 * 出参：
 *   user_message       : 落库的用户消息（提示词）
 *   assistant_message  : 落库的助手消息，attachments 含生成图（kind=image, data_url=base64 或 url）
 *   provider           : { provider_type, model }
 */

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['POST']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$body = chatReadJsonBody();

$conversationId = isset($body['conversation_id']) ? (int)$body['conversation_id'] : 0;
$providerId = isset($body['provider_id']) ? (int)$body['provider_id'] : 0;
$prompt = trim((string)($body['prompt'] ?? ''));
$originalPrompt = $prompt;
$size = trim((string)($body['size'] ?? '1024x1024'));
$n = max(1, min(4, (int)($body['n'] ?? 1)));
$quality = trim((string)($body['quality'] ?? 'standard'));
$rawReferences = isset($body['references']) && is_array($body['references']) ? $body['references'] : [];

if ($prompt === '') {
    Response::error('VALIDATION_FAILED', '请输入画图提示词', 400);
    exit;
}
if ($providerId <= 0) {
    Response::error('VALIDATION_FAILED', '请选择画图模型', 400);
    exit;
}
if (!preg_match('/^\d{3,5}x\d{3,5}$/', $size)) {
    $size = '1024x1024';
}
if (!in_array($quality, ['standard', 'hd', 'high', 'medium', 'low', 'auto'], true)) {
    $quality = 'standard';
}

$pdo = ChatDatabase::getInstance()->getPDO();
$conversationRepo = new ChatConversationRepository($pdo);
$messageRepo = new ChatMessageRepository($pdo);
$settingsRepo = new ChatSettingsRepository($pdo);
$imageStorage = new ChatImageStorageService($pdo);

try {
    $settingsRepo->ensureChatEnabled();
    $settingsRepo->enforceDailyUserLimit($userId);

    $provider = $settingsRepo->getRuntimeProvider($providerId, $userId);
    if ($provider === null) {
        Response::error('VALIDATION_FAILED', '所选模型不可用、未对你开放或配置不完整', 400);
        exit;
    }
    foreach (['api_key', 'model'] as $required) {
        if (trim((string)($provider[$required] ?? '')) === '') {
            Response::error('VALIDATION_FAILED', '画图模型配置不完整：缺少 ' . $required, 400);
            exit;
        }
    }

    if (ChatProviderEndpointResolver::resolveUrl($provider) === '') {
        Response::error('VALIDATION_FAILED', 'Image provider is missing endpoint URL.', 400);
        exit;
    }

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

    $references = sanitizeImageGenerationReferences($rawReferences, $messageRepo, $userId, $conversationId);
    $apiPrompt = $prompt;
    if (!empty($references['message_context'])) {
        $apiPrompt .= "\n\n参考历史消息：\n" . implode("\n\n", $references['message_context']);
    }

    // 落库：用户提示词
    $isFirstUserMessage = $messageRepo->countUserMessages($conversationId, $userId) === 0;
    $userMetadata = [];
    if (!empty($references['references']['messages']) || !empty($references['references']['images'])) {
        $userMetadata['references'] = $references['references'];
    }
    $userMessage = $messageRepo->add($conversationId, $userId, 'user', $originalPrompt, 'completed', '', $userMetadata);
    if ($isFirstUserMessage) {
        $conversation = $conversationRepo->updateTitleFromFirstMessage($conversationId, $userId, $originalPrompt) ?? $conversation;
    } else {
        $conversationRepo->touch($conversationId, $userId);
    }

    $metadata = [
        'provider' => ['provider_type' => $provider['provider_type'] ?? '', 'model' => $provider['model'] ?? ''],
        'image_gen' => true,
        'size' => $size,
        'quality' => $quality,
    ];
    $assistantMessage = $messageRepo->add($conversationId, $userId, 'assistant', '正在生成图片...', 'pending', '', $metadata, [], [
        'parent_user_message_id' => (int)$userMessage['id'],
        'sort_order' => (float)($userMessage['sort_order'] ?? 0) + 1,
    ]);
    $imageService = new ChatImageGenerationService($pdo, $imageStorage);
    $imageResult = $imageService->generate($provider, $userId, $conversationId, (int)$assistantMessage['id'], $apiPrompt, [
        'size' => $size,
        'quality' => $quality,
        'n' => $n,
        'max_count' => 8,
        'timeout_seconds' => max(60, AppConfig::int('API_TIMEOUT_SECONDS', 300)),
        'source' => 'image_generation',
        'tool_name' => 'manual_generate_image',
        'asset_metadata' => [
            'prompt' => mb_substr($apiPrompt, 0, 1000),
            'manual_image_generation' => true,
        ],
    ]);
    if (($imageResult['status'] ?? '') !== 'completed') {
        $errMsg = '画图失败：' . (string)($imageResult['error'] ?? '图像模型没有返回可用图片');
        $assistantMessage = $messageRepo->updateAssistant((int)$assistantMessage['id'], $userId, $errMsg, 'failed', '', $metadata, []) ?? $assistantMessage;
        Response::error('LLM_REQUEST_FAILED', $errMsg, 502);
        exit;
    }
    $assistantAttachments = is_array($imageResult['data']['attachments'] ?? null) ? $imageResult['data']['attachments'] : [];
    $replyText = '已生成 ' . count($assistantAttachments) . ' 张图片：';
    $metadata['count'] = count($assistantAttachments);
    $metadata['image_api'] = (string)($imageResult['metadata']['image_api'] ?? ChatProviderEndpointResolver::routeType($provider));
    $metadata['asset_ids'] = is_array($imageResult['data']['asset_ids'] ?? null) ? $imageResult['data']['asset_ids'] : [];
    $assistantMessage = $messageRepo->updateAssistant((int)$assistantMessage['id'], $userId, $replyText, 'completed', '', $metadata, $assistantAttachments) ?? $assistantMessage;

    try {
        $ledger = new ChatUsageLedger($pdo);
        $promptTokens = ChatTokenizer::estimate($apiPrompt);
        $completionTokens = ChatTokenizer::estimate($replyText);
        $ledger->record($userId, [
            'call_type' => 'image_generation',
            'status' => 'completed',
            'provider' => $provider,
            'provider_id' => (int)($provider['id'] ?? 0),
            'conversation_id' => $conversationId,
            'message_id' => (int)$assistantMessage['id'],
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            'metadata' => [
                'image_api' => $metadata['image_api'] ?? '',
                'size' => $size,
                'quality' => $quality,
                'count' => count($assistantAttachments),
            ],
        ]);
    } catch (Throwable $ledgerError) {
        AppLogger::warning('CHAT_LEDGER_FAILED', ['message' => $ledgerError->getMessage(), 'user_id' => $userId]);
    }

    Response::success([
        'conversation' => $conversationRepo->findForUser($conversationId, $userId),
        'user_message' => $userMessage,
        'assistant_message' => $assistantMessage,
        'provider' => ['provider_type' => $provider['provider_type'] ?? '', 'model' => $provider['model'] ?? ''],
    ]);
} catch (Throwable $e) {
    AppLogger::error('CHAT_GENERATE_IMAGE_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '画图失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

function sanitizeImageGenerationReferences(array $rawReferences, ChatMessageRepository $messageRepo, int $userId, int $conversationId): array {
    $messageIds = [];
    $imageRefs = [];
    foreach ($rawReferences as $ref) {
        if (!is_array($ref)) {
            continue;
        }
        $type = (string)($ref['type'] ?? '');
        $id = (int)($ref['id'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        if ($type === 'message' && count($messageIds) < 6) {
            $messageIds[] = $id;
        } elseif ($type === 'image' && count($imageRefs) < 6) {
            $imageRefs[] = ['id' => $id];
        }
    }
    $messageContext = [];
    $messageRefs = [];
    foreach ($messageRepo->findManyForUser($messageIds, $userId) as $message) {
        if ((int)($message['conversation_id'] ?? 0) !== $conversationId) {
            continue;
        }
        $text = trim((string)($message['content'] ?? ''));
        if ($text === '') {
            continue;
        }
        $role = (string)($message['role'] ?? '');
        $label = $role === 'assistant' ? '助手消息' : '用户消息';
        $messageContext[] = $label . ' #' . (int)$message['id'] . "：\n" . mb_substr($text, 0, 1500);
        $messageRefs[] = ['id' => (int)$message['id'], 'role' => $role, 'preview' => mb_substr($text, 0, 120)];
    }
    return [
        'message_context' => $messageContext,
        'references' => [
            'messages' => $messageRefs,
            'images' => $imageRefs,
        ],
    ];
}
