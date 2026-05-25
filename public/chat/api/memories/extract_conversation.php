<?php

require_once __DIR__ . '/../bootstrap.php';

chatRequireMethod(['POST']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$pdo = ChatDatabase::getInstance()->getPDO();
$conversationRepo = new ChatConversationRepository($pdo);
$messageRepo = new ChatMessageRepository($pdo);
$memoryRepo = new ChatMemoryRepository($pdo);
$settingsRepo = new ChatSettingsRepository($pdo);

try {
    $settingsRepo->ensureChatEnabled();

    $body = chatReadJsonBody();
    $conversationId = (int)($body['conversation_id'] ?? 0);
    $maxItems = isset($body['max_items']) ? (int)$body['max_items'] : 30;
    if ($conversationId <= 0) {
        Response::error('VALIDATION_FAILED', '会话 ID 无效', 400);
        exit;
    }

    $conversation = $conversationRepo->findForUser($conversationId, $userId);
    if ($conversation === null) {
        Response::error('NOT_FOUND', '会话不存在或无权访问', 404);
        exit;
    }

    $rows = $messageRepo->listByConversation($conversationId, $userId, 500);
    $textParts = [];
    foreach ($rows as $row) {
        $role = (string)($row['role'] ?? '');
        if (!in_array($role, ['user', 'assistant'], true)) continue;
        $content = trim((string)($row['content'] ?? ''));
        if ($content === '') continue;
        if (($row['status'] ?? '') === 'streaming' || ($row['status'] ?? '') === 'failed') continue;
        $label = $role === 'user' ? '用户' : '助手';
        $createdAt = trim((string)($row['created_at'] ?? ''));
        $textParts[] = '[' . $label . ($createdAt !== '' ? ' @ ' . $createdAt : '') . '] ' . $content;
    }
    if (empty($textParts)) {
        Response::error('VALIDATION_FAILED', '会话中没有可用的对话内容', 400);
        exit;
    }
    $text = implode("\n\n", $textParts);

    $provider = $settingsRepo->getMemoryRuntimeProviderForUser($userId);
    if ($provider === null) {
        Response::error('CHAT_PROVIDER_NOT_CONFIGURED', '未配置可用的提供商', 500);
        exit;
    }

    $settings = $settingsRepo->getAll();
    $maxChars = ChatMemoryExtractor::clampMaxChars($settings['chat.memory_extractor_max_chars'] ?? ChatMemoryExtractor::DEFAULT_MAX_INPUT_CHARS);

    $client = new ChatAIClient($provider);
    $extractor = new ChatMemoryExtractor($client);
    $sourceLabel = '会话「' . trim((string)($conversation['title'] ?? '未命名')) . '」';
    $result = $extractor->extract($text, [
        'source_label' => $sourceLabel,
        'max_items' => $maxItems,
        'max_chars' => $maxChars,
        'infer_single_source_timestamp' => true,
    ]);

    if (!empty($result['error']) && empty($result['items'])) {
        Response::error('MEMORY_EXTRACT_FAILED', $result['error'], 502, AppConfig::isDebug() ? ['raw' => $result['raw'] ?? ''] : null);
        exit;
    }
    foreach ($result['items'] as &$item) {
        if (is_array($item)) {
            $item['governance_model'] = (string)($provider['model'] ?? '');
        }
    }
    unset($item);

    $origin = 'extract:conv-' . $conversationId;
    $bulk = $memoryRepo->bulkCreate($userId, $result['items'], $origin);

    $embedding = chatTryIndexMemoryEmbeddings($settingsRepo, $memoryRepo, $userId, $bulk['rows']);

    Response::success([
        'created' => (int)$bulk['created'],
        'skipped' => (int)$bulk['skipped'],
        'items' => $bulk['rows'],
        'extracted' => count($result['items']),
        'truncated' => !empty($result['truncated']),
        'max_chars' => (int)($result['max_chars'] ?? $maxChars),
        'input_chars' => (int)($result['input_chars'] ?? 0),
        'embedding' => $embedding,
        'provider' => [
            'id' => (int)($provider['id'] ?? 0),
            'name' => (string)($provider['name'] ?? ''),
            'model' => (string)($provider['model'] ?? ''),
        ],
    ], '记忆提炼完成');
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_MEMORY_EXTRACT_CONV_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '记忆提炼失败：' . $e->getMessage(), 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
