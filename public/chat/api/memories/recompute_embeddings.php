<?php

require_once __DIR__ . '/../bootstrap.php';

chatRequireMethod(['POST']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$pdo = ChatDatabase::getInstance()->getPDO();
$memoryRepo = new ChatMemoryRepository($pdo);
$settingsRepo = new ChatSettingsRepository($pdo);

/**
 * 批量为缺失 / 失效的记忆补写 / 重算 embedding。
 * 输入: { batch_size?: int, ids?: int[] }（默认 50，最多 200）
 * 返回: { picked, success, failed, remaining_after, model, dim }
 *
 * 前端推荐：
 *   - 批量补齐：只传 batch_size，按可注入候选里的缺失/失效向量重算。
 *   - 单条按钮：传 ids，只处理指定记忆；不依赖顶部 pending_count。
 */
try {
    $settingsRepo->ensureChatEnabled();

    $body = chatReadJsonBody();
    $batchSize = max(1, min(200, (int)($body['batch_size'] ?? 50)));
    $ids = [];
    if (is_array($body['ids'] ?? null)) {
        $ids = array_values(array_filter(array_unique(array_map('intval', $body['ids'])), static fn(int $id): bool => $id > 0));
        $ids = array_slice($ids, 0, 50);
    }

    $provider = $settingsRepo->getEmbeddingRuntimeProviderForUser($userId);
    if ($provider === null) {
        Response::error('EMBEDDING_NOT_CONFIGURED', '尚未配置 Embedding 专用提供商，无法重算', 400);
        exit;
    }
    $client = new ChatEmbeddingClient($provider);
    $settings = $settingsRepo->getAll(true);
    if (!empty($settings['chat.memory_v2_enabled'])) {
        $memoryV2Store = new ChatMemoryV2Store(ChatMemoryV2Database::getInstance()->getPDO());
        $svc = new ChatMemoryV2EmbeddingService($memoryV2Store, $client);
        if (!empty($ids)) {
            $rows = [];
            foreach ($ids as $id) {
                $row = $memoryV2Store->findForUser($id, $userId);
                if (is_array($row) && trim((string)($row['content'] ?? '')) !== '') {
                    $rows[] = $row;
                }
            }
            $result = $svc->indexBatch($userId, $rows);
            $result['picked'] = count($rows);
            $result['remaining_after'] = 0;
        } else {
            $result = $svc->rebuildMissing($userId, $batchSize);
        }

        Response::success([
            'version' => 'v2',
            'picked' => (int)($result['picked'] ?? 0),
            'success' => (int)($result['success'] ?? 0),
            'failed' => (int)($result['failed'] ?? 0),
            'remaining_after' => (int)($result['remaining_after'] ?? 0),
            'model' => (string)($result['model'] ?? $client->getModel()),
            'dim' => (int)($result['dim'] ?? 0),
            'errors' => $result['errors'] ?? [],
        ], 'Memory V2 embedding rebuild completed.');
        exit;
    }
    $svc = new ChatMemoryEmbeddingService($memoryRepo, $client);
    if (!empty($ids)) {
        $rows = [];
        foreach ($ids as $id) {
            $row = $memoryRepo->findForUser($id, $userId);
            if (is_array($row) && trim((string)($row['content'] ?? '')) !== '') {
                $rows[] = $row;
            }
        }
        $result = $svc->indexBatch($userId, $rows);
        $result['picked'] = count($rows);
        $result['remaining_after'] = 0;
    } else {
        $result = $svc->rebuildMissing($userId, $batchSize);
    }

    Response::success([
        'picked' => (int)($result['picked'] ?? 0),
        'success' => (int)($result['success'] ?? 0),
        'failed' => (int)($result['failed'] ?? 0),
        'remaining_after' => (int)($result['remaining_after'] ?? 0),
        'model' => (string)($result['model'] ?? $client->getModel()),
        'dim' => (int)($result['dim'] ?? 0),
        'errors' => $result['errors'] ?? [],
    ], '批量重算完成');
} catch (Throwable $e) {
    AppLogger::error('CHAT_MEMORY_EMBED_REBUILD_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '批量重算失败：' . $e->getMessage(), 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
