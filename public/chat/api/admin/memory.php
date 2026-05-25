<?php

require_once __DIR__ . '/../bootstrap.php';
require_once API_DIR . '/classes/Permission.php';

chatRequireMethod(['GET', 'POST']);
Permission::requireSuperAdmin();

try {
    $chatPdo = ChatDatabase::getInstance()->getPDO();
    $mainPdo = Database::getInstance()->getPDO();
    $settingsRepo = new ChatSettingsRepository($chatPdo);
    $inspector = new ChatMemoryAdminInspector($chatPdo);
    $memoryV2Pdo = ChatMemoryV2Database::getInstance()->getPDO();
    $memoryV2Store = new ChatMemoryV2Store($memoryV2Pdo);
    $memoryV2Suggestions = new ChatMemoryV2SuggestionRepository($memoryV2Pdo);
    $memoryV2Jobs = new ChatMemoryV2JobRepository($memoryV2Pdo);
    $memoryV2ChangeLog = new ChatMemoryV2ChangeLogRepository($memoryV2Pdo);
    $memoryV2Cleanup = new ChatMemoryV2CleanupService($memoryV2Store, $memoryV2Suggestions, $memoryV2Jobs, $memoryV2ChangeLog, $settingsRepo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = chatReadJsonBody();
        $action = trim((string)($body['action'] ?? 'save_settings'));

        if ($action === 'save_settings') {
            $input = is_array($body['settings'] ?? null) ? $body['settings'] : [];
            $allowed = [
                'chat.memory_enabled',
                'chat.memory_v2_enabled',
                'chat.memory_v2_read_enabled',
                'chat.memory_v2_write_enabled',
                'chat.memory_v2_review_threshold',
                'chat.memory_v2_auto_apply_threshold',
                'chat.memory_v2_cleanup_max_rounds',
                'chat.memory_v2_cleanup_strong_threshold',
                'chat.memory_v2_cleanup_medium_threshold',
                'chat.memory_v2_cleanup_cluster_limit',
                'chat.memory_limit',
                'chat.auto_memory_enabled',
                'chat.auto_memory_min_new_messages',
                'chat.auto_memory_max_items_per_run',
                'chat.auto_memory_quiet_seconds',
                'chat.embedding_top_k',
            ];
            $payload = [];
            foreach ($allowed as $key) {
                if (array_key_exists($key, $input)) {
                    $payload[$key] = $input[$key];
                }
            }
            $saved = $settingsRepo->saveSettings($payload, SessionManager::getUserId());
            Response::success([
                'settings' => ChatMemoryAdminInspector::memorySettings($saved),
            ], '记忆治理设置已保存');
            exit;
        }

        if ($action === 'bulk_update') {
            $userId = max(0, (int)($body['user_id'] ?? 0));
            $selection = trim((string)($body['selection'] ?? 'ids'));
            $requestNow = trim((string)($body['request_now'] ?? ''));
            $filters = is_array($body['filters'] ?? null) ? $body['filters'] : [];
            $operation = trim((string)($body['operation'] ?? ''));
            $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
            $confirmed = !empty($body['confirmed']);

            if ($selection === 'filtered') {
                if (!$confirmed) {
                    throw new InvalidArgumentException('处理当前筛选结果需要二次确认');
                }
                $ids = $inspector->resolveMemoryIds($userId, $requestNow, $filters, 5000);
            } else {
                $rawIds = is_array($body['ids'] ?? null) ? $body['ids'] : [];
                $ids = array_map('intval', $rawIds);
            }

            if ($operation === 'soft_delete' && !$confirmed) {
                throw new InvalidArgumentException('软删除记忆需要二次确认');
            }

            $result = $inspector->bulkUpdateMemories($userId, $ids, $operation, $payload);
            Response::success($result, $result['message'] ?? '批量操作已完成');
            exit;
        }

        if ($action === 'model_reclassify') {
            $userId = max(0, (int)($body['user_id'] ?? 0));
            $selection = trim((string)($body['selection'] ?? 'ids'));
            $requestNow = trim((string)($body['request_now'] ?? ''));
            $filters = is_array($body['filters'] ?? null) ? $body['filters'] : [];
            $maxItems = max(1, min(50, (int)($body['max_items'] ?? 25)));
            $confirmed = !empty($body['confirmed']);

            if ($selection === 'filtered') {
                if (!$confirmed) {
                    throw new InvalidArgumentException('重算当前筛选结果需要二次确认');
                }
                $ids = $inspector->resolveMemoryIds($userId, $requestNow, $filters, $maxItems);
            } else {
                $rawIds = is_array($body['ids'] ?? null) ? $body['ids'] : [];
                $ids = array_map('intval', $rawIds);
            }

            $result = $inspector->reclassifyMemoriesWithModel($userId, $ids, $maxItems);
            $embedding = null;
            if (!empty($result['embedding_rows']) && is_array($result['embedding_rows'])) {
                $embedding = chatTryIndexMemoryEmbeddings($settingsRepo, new ChatMemoryRepository($chatPdo), $userId, $result['embedding_rows']);
            }
            unset($result['new_rows']);
            unset($result['embedding_rows']);
            $result['embedding'] = $embedding;
            Response::success($result, $result['message'] ?? '模型记忆重算完成');
            exit;
        }

        if ($action === 'memory_v2_cleanup_start') {
            $userId = max(0, (int)($body['user_id'] ?? 0));
            $job = $memoryV2Cleanup->start($userId, is_array($body['options'] ?? null) ? $body['options'] : []);
            $job = $memoryV2Cleanup->runJob((int)$job['id'], max(1, min(50, (int)($body['step_limit'] ?? 8))));
            Response::success(['job' => $job], 'Memory V2 cleanup started.');
            exit;
        }

        if ($action === 'memory_v2_cleanup_step' || $action === 'memory_v2_cleanup_retry') {
            $jobId = max(0, (int)($body['job_id'] ?? 0));
            if ($jobId <= 0) {
                $latest = $memoryV2Cleanup->latest();
                $jobId = (int)($latest['id'] ?? 0);
            }
            if ($jobId <= 0) {
                throw new InvalidArgumentException('No cleanup job found.');
            }
            $job = $memoryV2Cleanup->runJob($jobId, max(1, min(50, (int)($body['step_limit'] ?? 8))));
            Response::success(['job' => $job], 'Memory V2 cleanup step finished.');
            exit;
        }

        if ($action === 'memory_v2_cleanup_cancel') {
            $jobId = max(0, (int)($body['job_id'] ?? 0));
            if ($jobId <= 0) {
                throw new InvalidArgumentException('Cleanup job ID is required.');
            }
            Response::success(['job' => $memoryV2Cleanup->cancel($jobId)], 'Memory V2 cleanup cancelled.');
            exit;
        }

        if ($action === 'memory_v2_recompute_embeddings') {
            $userId = max(0, (int)($body['user_id'] ?? 0));
            if ($userId <= 0) {
                throw new InvalidArgumentException('User ID is required.');
            }
            $batchSize = max(1, min(200, (int)($body['batch_size'] ?? 80)));
            $provider = $settingsRepo->getEmbeddingRuntimeProviderForUser($userId);
            if ($provider === null) {
                throw new InvalidArgumentException('Embedding provider is not configured.');
            }
            $client = new ChatEmbeddingClient($provider);
            if (trim((string)$client->getModel()) === '') {
                throw new InvalidArgumentException('Embedding model is not configured.');
            }
            $service = new ChatMemoryV2EmbeddingService($memoryV2Store, $client);
            $result = $service->rebuildMissing($userId, $batchSize);
            Response::success([
                'result' => [
                    'picked' => (int)($result['picked'] ?? 0),
                    'success' => (int)($result['success'] ?? 0),
                    'failed' => (int)($result['failed'] ?? 0),
                    'remaining_after' => (int)($result['remaining_after'] ?? 0),
                    'model' => (string)($result['model'] ?? $client->getModel()),
                    'dim' => (int)($result['dim'] ?? 0),
                    'errors' => $result['errors'] ?? [],
                ],
            ], 'Memory V2 embeddings recomputed.');
            exit;
        }

        if ($action === 'memory_v2_apply_suggestion') {
            $userId = max(0, (int)($body['user_id'] ?? 0));
            $suggestionId = max(0, (int)($body['suggestion_id'] ?? 0));
            $force = !empty($body['force']);
            Response::success(['result' => $memoryV2Cleanup->applySuggestion($userId, $suggestionId, $force)], 'Memory suggestion applied.');
            exit;
        }

        if ($action === 'memory_v2_reject_suggestion') {
            $userId = max(0, (int)($body['user_id'] ?? 0));
            $suggestionId = max(0, (int)($body['suggestion_id'] ?? 0));
            Response::success(['suggestion' => $memoryV2Cleanup->rejectSuggestion($userId, $suggestionId)], 'Memory suggestion rejected.');
            exit;
        }

        if ($action === 'memory_v2_bulk_update') {
            $userId = max(0, (int)($body['user_id'] ?? 0));
            $operation = strtolower(trim((string)($body['operation'] ?? '')));
            $rawIds = is_array($body['ids'] ?? null) ? $body['ids'] : [];
            $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn(int $id): bool => $id > 0)));
            if ($userId <= 0) {
                throw new InvalidArgumentException('需先选择用户');
            }
            if (empty($ids)) {
                throw new InvalidArgumentException('需先选择记忆');
            }
            if (count($ids) > 5000) {
                throw new InvalidArgumentException('单次最多处理 5000 条记忆');
            }
            if (!in_array($operation, ['activate', 'archive', 'hard_delete'], true)) {
                throw new InvalidArgumentException('未知批量操作');
            }
            if ($operation === 'hard_delete' && empty($body['confirmed'])) {
                throw new InvalidArgumentException('硬删除需要二次确认');
            }

            $updated = 0;
            $deleted = 0;
            $skipped = 0;
            $startedTransaction = false;
            if (!$memoryV2Pdo->inTransaction()) {
                $memoryV2Pdo->beginTransaction();
                $startedTransaction = true;
            }

            try {
                foreach ($ids as $id) {
                    $before = $memoryV2Store->findForUser($id, $userId);
                    if (!is_array($before)) {
                        $skipped++;
                        continue;
                    }

                    if ($operation === 'hard_delete') {
                        if (!in_array((string)($before['status'] ?? ''), ['pending', 'archived'], true)) {
                            $skipped++;
                            continue;
                        }
                        if ($memoryV2Store->hardDelete($id, $userId)) {
                            $memoryV2ChangeLog->record($userId, 'manual_bulk_hard_delete', $id, 0, $before, [], ['source' => 'admin_memory_center']);
                            $deleted++;
                        } else {
                            $skipped++;
                        }
                        continue;
                    }

                    $nextStatus = $operation === 'activate' ? 'active' : 'archived';
                    if ((string)($before['status'] ?? '') === $nextStatus) {
                        $skipped++;
                        continue;
                    }
                    $after = $memoryV2Store->update($id, $userId, ['status' => $nextStatus]);
                    if (is_array($after)) {
                        $memoryV2ChangeLog->record(
                            $userId,
                            $operation === 'activate' ? 'manual_bulk_activate' : 'manual_bulk_archive',
                            $id,
                            0,
                            $before,
                            $after,
                            ['source' => 'admin_memory_center']
                        );
                        $updated++;
                    } else {
                        $skipped++;
                    }
                }
                if ($startedTransaction) {
                    $memoryV2Pdo->commit();
                }
            } catch (Throwable $e) {
                if ($startedTransaction && $memoryV2Pdo->inTransaction()) {
                    $memoryV2Pdo->rollBack();
                }
                throw $e;
            }

            Response::success([
                'operation' => $operation,
                'requested' => count($ids),
                'updated' => $updated,
                'deleted' => $deleted,
                'skipped' => $skipped,
            ], 'Memory V2 bulk operation finished.');
            exit;
        }

        if ($action === 'memory_v2_bulk_archive') {
            $userId = max(0, (int)($body['user_id'] ?? 0));
            $rawIds = is_array($body['ids'] ?? null) ? $body['ids'] : [];
            $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn(int $id): bool => $id > 0)));
            if ($userId <= 0) {
                throw new InvalidArgumentException('需先选择用户');
            }
            if (empty($ids)) {
                throw new InvalidArgumentException('需先选择记忆');
            }
            $updated = 0;
            $skipped = 0;
            foreach ($ids as $id) {
                $before = $memoryV2Store->findForUser($id, $userId);
                if (!is_array($before) || (string)($before['status'] ?? '') === 'archived') {
                    $skipped++;
                    continue;
                }
                $after = $memoryV2Store->update($id, $userId, ['status' => 'archived']);
                if (is_array($after)) {
                    $memoryV2ChangeLog->record($userId, 'manual_bulk_archive', $id, 0, $before, $after, ['source' => 'admin_memory_center']);
                    $updated++;
                } else {
                    $skipped++;
                }
            }
            Response::success(['updated' => $updated, 'skipped' => $skipped], 'Memory V2 items archived.');
            exit;
        }

        Response::error('INVALID_ACTION', '未知操作', 400);
        exit;
    }

    $action = trim((string)($_GET['action'] ?? 'overview'));

    if ($action === 'overview') {
        $overview = $inspector->overview();
        $settings = $settingsRepo->getAll(true);
        if (!empty($settings['chat.memory_v2_enabled'])) {
            $stats = $memoryV2Store->countGroupedAll();
            $stats['pending_suggestions'] = $memoryV2Suggestions->countPendingAll();
            $latestJob = $memoryV2Cleanup->latest();
            $overview['v2'] = [
                'enabled' => true,
                'stats' => $stats,
                'latest_cleanup_job' => $latestJob,
                'settings' => [
                    'review_threshold' => (float)($settings['chat.memory_v2_review_threshold'] ?? 0.5),
                    'auto_apply_threshold' => (float)($settings['chat.memory_v2_auto_apply_threshold'] ?? 0.88),
                    'cleanup_max_rounds' => (int)($settings['chat.memory_v2_cleanup_max_rounds'] ?? 3),
                    'cleanup_strong_threshold' => (float)($settings['chat.memory_v2_cleanup_strong_threshold'] ?? 0.92),
                    'cleanup_medium_threshold' => (float)($settings['chat.memory_v2_cleanup_medium_threshold'] ?? 0.82),
                    'cleanup_cluster_limit' => (int)($settings['chat.memory_v2_cleanup_cluster_limit'] ?? 8),
                ],
            ];
        }
        Response::success($overview);
        exit;
    }

    if ($action === 'memory_v2_cleanup_status') {
        $jobId = max(0, (int)($_GET['job_id'] ?? 0));
        $job = $jobId > 0 ? $memoryV2Jobs->find($jobId) : $memoryV2Cleanup->latest();
        Response::success(['job' => $job]);
        exit;
    }

    if ($action === 'memory_v2_suggestions') {
        $userId = max(0, (int)($_GET['user_id'] ?? 0));
        if ($userId <= 0) {
            throw new InvalidArgumentException('User ID is required.');
        }
        Response::success([
            'suggestions' => $memoryV2Suggestions->listPending($userId, max(1, min(500, (int)($_GET['limit'] ?? 100)))),
            'pending_count' => $memoryV2Suggestions->countPending($userId),
        ]);
        exit;
    }

    if ($action === 'users') {
        $settings = $settingsRepo->getAll(true);
        if (!empty($settings['chat.memory_v2_enabled'])) {
            $rows = $memoryV2Pdo->query("SELECT user_id,
                    COUNT(*) AS total,
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active,
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN status = 'archived' THEN 1 ELSE 0 END) AS archived,
                    MAX(updated_at) AS last_memory_at
                FROM memory_items
                WHERE status <> 'deleted' AND deleted_at IS NULL
                GROUP BY user_id
                ORDER BY last_memory_at DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $userIds = array_map(static fn(array $row): int => (int)($row['user_id'] ?? 0), $rows);
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));
            $users = [];
            if (!empty($userIds)) {
                $stmt = $mainPdo->prepare("SELECT id, username, display_name, role, status FROM users WHERE id IN ({$placeholders})");
                $stmt->execute($userIds);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $users[(int)$row['id']] = $row;
                }
            }
            $pendingSuggestions = [];
            if (!empty($userIds)) {
                $stmt = $memoryV2Pdo->prepare("SELECT user_id, COUNT(*) AS count
                    FROM memory_change_suggestions
                    WHERE status = 'pending' AND user_id IN ({$placeholders})
                    GROUP BY user_id");
                $stmt->execute($userIds);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $pendingSuggestions[(int)$row['user_id']] = (int)($row['count'] ?? 0);
                }
            }
            $out = [];
            foreach ($rows as $row) {
                $userId = (int)($row['user_id'] ?? 0);
                $user = $users[$userId] ?? [];
                $out[] = [
                    'user_id' => $userId,
                    'username' => (string)($user['username'] ?? ('用户 #' . $userId)),
                    'display_name' => (string)($user['display_name'] ?? ''),
                    'role' => (string)($user['role'] ?? ''),
                    'status' => (string)($user['status'] ?? ''),
                    'total' => (int)($row['total'] ?? 0),
                    'enabled' => (int)($row['active'] ?? 0),
                    'provisional' => (int)($row['pending'] ?? 0),
                    'pending_suggestions' => (int)($pendingSuggestions[$userId] ?? 0),
                    'archived' => (int)($row['archived'] ?? 0),
                    'temporary_state' => 0,
                    'last_memory_at' => (string)($row['last_memory_at'] ?? ''),
                ];
            }
            Response::success(['users' => $out]);
            exit;
        }
        Response::success(['users' => $inspector->listUsers($mainPdo)]);
        exit;
    }

    if ($action === 'memories') {
        $userId = max(0, (int)($_GET['user_id'] ?? 0));
        $limit = max(1, min(500, (int)($_GET['limit'] ?? 120)));
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $requestNow = trim((string)($_GET['request_now'] ?? ''));
        $filters = [
            'keyword' => trim((string)($_GET['keyword'] ?? '')),
            'status' => trim((string)($_GET['status'] ?? '')),
            'governance_status' => trim((string)($_GET['governance_status'] ?? '')),
            'memory_type' => trim((string)($_GET['memory_type'] ?? '')),
            'subject_key' => trim((string)($_GET['subject_key'] ?? '')),
            'source' => trim((string)($_GET['source'] ?? '')),
            'embedding_status' => trim((string)($_GET['embedding_status'] ?? '')),
        ];
        $settings = $settingsRepo->getAll(true);
        if (!empty($settings['chat.memory_v2_enabled'])) {
            if ($userId <= 0) {
                throw new InvalidArgumentException('需先选择用户');
            }
            $embeddingProvider = $settingsRepo->getEmbeddingRuntimeProviderForUser($userId);
            $currentEmbeddingModel = '';
            if ($embeddingProvider !== null) {
                $caps = is_array($embeddingProvider['capabilities'] ?? null) ? $embeddingProvider['capabilities'] : [];
                $embedCfg = is_array($caps['embedding'] ?? null) ? $caps['embedding'] : [];
                $currentEmbeddingModel = trim((string)($embedCfg['model'] ?? '')) !== ''
                    ? trim((string)$embedCfg['model'])
                    : trim((string)($embeddingProvider['model'] ?? ''));
            }
            $rows = $memoryV2Store->listByUser($userId, 10000, $currentEmbeddingModel, 0);
            $statusFilter = trim((string)($filters['status'] ?? ''));
            if ($statusFilter !== '') {
                $allowedStatuses = array_values(array_intersect(
                    array_map(static fn(string $status): string => strtolower(trim($status)), explode(',', $statusFilter)),
                    ['active', 'pending', 'archived']
                ));
                if (!empty($allowedStatuses)) {
                    $rows = array_values(array_filter($rows, static function (array $row) use ($allowedStatuses): bool {
                        return in_array((string)($row['status'] ?? ''), $allowedStatuses, true);
                    }));
                }
            }
            $keyword = trim((string)($filters['keyword'] ?? ''));
            if ($keyword !== '') {
                $rows = array_values(array_filter($rows, static function (array $row) use ($keyword): bool {
                    return stripos((string)($row['content'] ?? ''), $keyword) !== false
                        || stripos((string)($row['source'] ?? ''), $keyword) !== false
                        || stripos((string)($row['kind'] ?? ''), $keyword) !== false;
                }));
            }
            $embeddingStatus = trim((string)($filters['embedding_status'] ?? ''));
            if ($embeddingStatus !== '') {
                $rows = array_values(array_filter($rows, static function (array $row) use ($embeddingStatus): bool {
                    return (string)($row['embedding_status'] ?? '') === $embeddingStatus;
                }));
            }
            $total = count($rows);
            $slice = array_slice($rows, $offset, $limit);
            $archiveSourceLabelForAction = static function (string $action): string {
                $action = strtolower(trim($action));
                if ($action === '') {
                    return '';
                }
                if (strpos($action, 'hard_delete') !== false) {
                    return '硬删除';
                }
                if (strpos($action, 'cleanup') !== false) {
                    return '清洗归档';
                }
                if (strpos($action, 'suggestion') !== false) {
                    return strpos($action, 'archive') !== false ? '建议归档' : '建议处理';
                }
                if (strpos($action, 'manual') !== false) {
                    return strpos($action, 'archive') !== false ? '手动停用' : '手动处理';
                }
                if (strpos($action, 'archive') !== false) {
                    return '归档';
                }
                return $action;
            };
            $lastLogByMemoryId = [];
            $memoryIds = array_values(array_filter(array_map(static fn(array $row): int => (int)($row['id'] ?? 0), $slice)));
            if (!empty($memoryIds)) {
                $placeholders = implode(',', array_fill(0, count($memoryIds), '?'));
                $stmt = $memoryV2Pdo->prepare("SELECT memory_id, action, created_at
                    FROM memory_change_log
                    WHERE memory_id IN ({$placeholders})
                    ORDER BY memory_id ASC, id DESC");
                $stmt->execute($memoryIds);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $logRow) {
                    $memoryId = (int)($logRow['memory_id'] ?? 0);
                    if ($memoryId > 0 && !isset($lastLogByMemoryId[$memoryId])) {
                        $lastLogByMemoryId[$memoryId] = $logRow;
                    }
                }
            }
            foreach ($slice as &$row) {
                $memoryId = (int)($row['id'] ?? 0);
                if ($memoryId > 0 && isset($lastLogByMemoryId[$memoryId])) {
                    $log = $lastLogByMemoryId[$memoryId];
                    $action = (string)($log['action'] ?? '');
                    $row['last_change_action'] = $action;
                    $row['last_change_label'] = $archiveSourceLabelForAction($action);
                    $row['last_change_at'] = (string)($log['created_at'] ?? '');
                }
                if ((string)($row['status'] ?? '') === 'archived' && empty($row['last_change_label'])) {
                    $row['last_change_label'] = '已停用';
                }
            }
            unset($row);
            $statusCounts = $memoryV2Store->countGroupedByUser($userId);
            $statusCounts['pending_suggestions'] = $memoryV2Suggestions->countPending($userId);
            Response::success([
                'version' => 'v2',
                'memories' => $slice,
                'total' => $total,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $total,
                'request_now' => $requestNow,
                'memory_limit' => $limit,
                'embedding_model' => $currentEmbeddingModel,
                'status_counts' => $statusCounts,
            ]);
            exit;
        }
        Response::success($inspector->listMemories($userId, $requestNow, $limit, $offset, $filters));
        exit;
    }

    Response::error('INVALID_ACTION', '未知操作', 400);
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_ADMIN_MEMORY_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '记忆治理加载失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
