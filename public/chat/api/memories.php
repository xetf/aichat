<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET', 'POST', 'PATCH', 'DELETE']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$pdo = ChatDatabase::getInstance()->getPDO();
$memoryRepo = new ChatMemoryRepository($pdo);
$settingsRepo = new ChatSettingsRepository($pdo);

try {
    $settings = $settingsRepo->getAll(true);
    $useMemoryV2 = !empty($settings['chat.memory_v2_enabled']);
    if ($useMemoryV2) {
        $memoryV2Pdo = ChatMemoryV2Database::getInstance()->getPDO();
        $memoryV2Store = new ChatMemoryV2Store($memoryV2Pdo);
        $changeLog = new ChatMemoryV2ChangeLogRepository($memoryV2Pdo);
        $suggestions = new ChatMemoryV2SuggestionRepository($memoryV2Pdo);
        $semanticReview = new ChatMemoryV2SemanticReviewService($memoryV2Store, $suggestions, $changeLog, $settingsRepo);
        $embeddingProvider = $settingsRepo->getEmbeddingRuntimeProviderForUser($userId);
        $currentEmbeddingModel = '';
        if ($embeddingProvider !== null) {
            $caps = is_array($embeddingProvider['capabilities'] ?? null) ? $embeddingProvider['capabilities'] : [];
            $embedCfg = is_array($caps['embedding'] ?? null) ? $caps['embedding'] : [];
            $currentEmbeddingModel = trim((string)($embedCfg['model'] ?? '')) !== ''
                ? trim((string)$embedCfg['model'])
                : trim((string)($embeddingProvider['model'] ?? ''));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $missingCount = $currentEmbeddingModel !== '' ? $memoryV2Store->countMissingEmbedding($userId, $currentEmbeddingModel) : 0;
            $page = max(1, (int)($_GET['page'] ?? 1));
            $perPage = max(1, min(200, (int)($_GET['limit'] ?? 50)));
            $offset = ($page - 1) * $perPage;
            $stats = $memoryV2Store->countGroupedByUser($userId);
            $filters = [
                'source' => strtolower(trim((string)($_GET['source'] ?? 'all'))),
                'status' => strtolower(trim((string)($_GET['status'] ?? 'all'))),
                'query' => trim((string)($_GET['query'] ?? '')),
            ];
            $rows = $memoryV2Store->listByUser($userId, 10000, $currentEmbeddingModel, 0);
            $rows = array_values(array_filter($rows, static function (array $row) use ($filters): bool {
                if ((string)($row['status'] ?? '') !== 'active') {
                    return false;
                }
                if ($filters['status'] === 'disabled') {
                    return false;
                }
                if ($filters['source'] === 'manual' && !in_array((string)($row['source'] ?? ''), ['manual', 'imported'], true)) {
                    return false;
                }
                if ($filters['source'] === 'auto' && in_array((string)($row['source'] ?? ''), ['manual', 'imported'], true)) {
                    return false;
                }
                if ($filters['status'] === 'pinned' && (int)($row['weight'] ?? $row['importance'] ?? 0) < 9) {
                    return false;
                }
                if ($filters['status'] === 'vector' && !in_array((string)($row['embedding_status'] ?? ''), ['pending', 'stale'], true)) {
                    return false;
                }
                if ($filters['query'] !== '') {
                    $haystack = implode(' ', [
                        (string)($row['content'] ?? ''),
                        (string)($row['kind'] ?? $row['memory_type'] ?? ''),
                        (string)($row['source'] ?? ''),
                    ]);
                    if (stripos($haystack, $filters['query']) === false) {
                        return false;
                    }
                }
                return true;
            }));
            $total = count($rows);
            $manualCount = 0;
            $autoCount = 0;
            foreach ($rows as $row) {
                if (in_array((string)($row['source'] ?? ''), ['manual', 'imported'], true)) {
                    $manualCount++;
                } else {
                    $autoCount++;
                }
            }
            Response::success([
                'version' => 'v2',
                'memories' => array_slice($rows, $offset, $perPage),
                'total' => $total,
                'enabled_count' => $total,
                'manual_count' => $manualCount,
                'auto_count' => $autoCount,
                'pending_count' => $suggestions->countPending($userId),
                'archived_count' => (int)($stats['archived'] ?? 0),
                'suggestions_pending_count' => $suggestions->countPending($userId),
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => ($offset + $perPage) < $total,
                'embedding' => [
                    'enabled' => $currentEmbeddingModel !== '',
                    'model' => $currentEmbeddingModel,
                    'pending_count' => $missingCount,
                ],
            ]);
            exit;
        }

        if (empty($settings['chat.memory_v2_write_enabled'])) {
            Response::error('MEMORY_V2_WRITE_DISABLED', 'Memory V2 write switch is disabled.', 403);
            exit;
        }

        $body = chatReadJsonBody();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $content = trim((string)($body['content'] ?? ''));
            $review = $semanticReview->review($userId, $content, [
                'action' => 'create',
                'kind' => (string)($body['memory_type'] ?? $body['kind'] ?? $body['category'] ?? 'other'),
                'importance' => (int)($body['weight'] ?? $body['importance'] ?? 0),
                'confidence' => (float)($body['confidence'] ?? ($settings['chat.memory_v2_review_threshold'] ?? 0.5)),
                'source' => 'memory_center',
                'reason' => (string)($body['reason'] ?? 'Manual memory center create.'),
                'metadata' => [
                    'created_from' => 'memory_center',
                    'importance' => (int)($body['weight'] ?? $body['importance'] ?? 0),
                ],
            ]);
            $applied = is_array($review['applied'] ?? null) ? $review['applied'] : [];
            $memory = is_array($applied['memory'] ?? null) ? $applied['memory'] : null;
            if ($memory !== null && !empty($memory['id'])) {
                Response::success([
                    'memory' => $memoryV2Store->hydrateForLegacyUi($memory, $currentEmbeddingModel),
                    'review' => $review,
                ], 'Memory reviewed and saved.', [], 201);
                exit;
            }
            Response::success([
                'memory' => null,
                'review' => $review,
                'suggestion' => $review['suggestion'] ?? null,
            ], 'Memory suggestion is pending review.', [], 202);
            exit;
        }

        $memoryId = isset($_GET['id']) ? (int)$_GET['id'] : (int)($body['id'] ?? 0);
        if ($memoryId <= 0) {
            Response::error('VALIDATION_FAILED', 'Invalid memory ID.', 400);
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
            $before = $memoryV2Store->findForUser($memoryId, $userId) ?: [];
            if (!$memoryV2Store->softDelete($memoryId, $userId)) {
                Response::error('NOT_FOUND', 'Memory not found or access denied.', 404);
                exit;
            }
            $changeLog->record($userId, 'manual_delete', $memoryId, 0, $before, []);
            Response::success(['deleted' => true], 'Memory deleted.');
            exit;
        }

        $fields = [];
        foreach (['content', 'enabled', 'weight', 'importance', 'kind', 'memory_type', 'confidence', 'status'] as $key) {
            if (array_key_exists($key, $body)) {
                $fields[$key] = $body[$key];
            }
        }
        $before = $memoryV2Store->findForUser($memoryId, $userId) ?: [];
        if (empty($before)) {
            Response::error('NOT_FOUND', 'Memory not found or access denied.', 404);
            exit;
        }
        if (array_key_exists('content', $fields)) {
            $review = $semanticReview->review($userId, trim((string)$fields['content']), [
                'action' => 'update',
                'target_memory_id' => $memoryId,
                'kind' => (string)($fields['kind'] ?? $fields['memory_type'] ?? ($before['kind'] ?? 'other')),
                'confidence' => (float)($fields['confidence'] ?? ($settings['chat.memory_v2_review_threshold'] ?? ($before['confidence'] ?? 0.5))),
                'source' => 'memory_center',
                'reason' => 'Manual memory center update.',
                'metadata' => ['updated_from' => 'memory_center'],
            ]);
            $applied = is_array($review['applied'] ?? null) ? $review['applied'] : [];
            $memory = is_array($applied['memory'] ?? null) ? $applied['memory'] : null;
            if ($memory !== null && !empty($memory['id'])) {
                Response::success([
                    'memory' => $memoryV2Store->hydrateForLegacyUi($memory, $currentEmbeddingModel),
                    'review' => $review,
                ], 'Memory reviewed and updated.');
                exit;
            }
            Response::success([
                'memory' => $memoryV2Store->hydrateForLegacyUi($before, $currentEmbeddingModel),
                'review' => $review,
                'suggestion' => $review['suggestion'] ?? null,
            ], 'Memory update is pending review.', [], 202);
            exit;
        }
        $updated = $memoryV2Store->update($memoryId, $userId, $fields);
        if ($updated === null) {
            Response::error('NOT_FOUND', 'Memory not found or access denied.', 404);
            exit;
        }
        $changeLog->record($userId, 'manual_update', $memoryId, 0, $before, $updated);
        $semanticReview->indexMemoryIfPossible($userId, [$updated]);
        Response::success(['memory' => $memoryV2Store->hydrateForLegacyUi($updated, $currentEmbeddingModel)], 'Memory updated.');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $embeddingProvider = $settingsRepo->getEmbeddingRuntimeProviderForUser($userId);
        $currentEmbeddingModel = '';
        if ($embeddingProvider !== null) {
            $caps = is_array($embeddingProvider['capabilities'] ?? null) ? $embeddingProvider['capabilities'] : [];
            $embedCfg = is_array($caps['embedding'] ?? null) ? $caps['embedding'] : [];
            $currentEmbeddingModel = trim((string)($embedCfg['model'] ?? '')) !== ''
                ? trim((string)$embedCfg['model'])
                : trim((string)($embeddingProvider['model'] ?? ''));
        }
        $missingCount = $currentEmbeddingModel !== '' ? $memoryRepo->countMissingEmbedding($userId, $currentEmbeddingModel) : 0;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = max(1, min(200, (int)($_GET['limit'] ?? 50)));
        $offset = ($page - 1) * $perPage;
        $stats = $memoryRepo->countGroupedByUser($userId);
        $filters = [
            'source' => strtolower(trim((string)($_GET['source'] ?? 'all'))),
            'status' => strtolower(trim((string)($_GET['status'] ?? 'all'))),
            'query' => trim((string)($_GET['query'] ?? '')),
        ];
        $rows = $memoryRepo->listByUser($userId, 10000, $currentEmbeddingModel, 0);
        $rows = array_values(array_filter($rows, static function (array $row) use ($filters): bool {
            if (empty($row['enabled'])) {
                return false;
            }
            if ($filters['status'] === 'disabled') {
                return false;
            }
            $source = (string)($row['source'] ?? $row['origin'] ?? '');
            $isAuto = stripos($source, 'auto:') === 0 || !in_array($source, ['manual', 'imported'], true);
            if ($filters['source'] === 'manual' && $isAuto) {
                return false;
            }
            if ($filters['source'] === 'auto' && !$isAuto) {
                return false;
            }
            if ($filters['status'] === 'pinned' && (int)($row['weight'] ?? 0) < 9) {
                return false;
            }
            if ($filters['status'] === 'vector' && !in_array((string)($row['embedding_status'] ?? ''), ['pending', 'stale'], true)) {
                return false;
            }
            if ($filters['query'] !== '') {
                $haystack = implode(' ', [
                    (string)($row['content'] ?? ''),
                    (string)($row['category'] ?? ''),
                    (string)($row['memory_type'] ?? ''),
                    $source,
                ]);
                if (stripos($haystack, $filters['query']) === false) {
                    return false;
                }
            }
            return true;
        }));
        $total = count($rows);
        $manualCount = 0;
        $autoCount = 0;
        foreach ($rows as $row) {
            $source = (string)($row['source'] ?? $row['origin'] ?? '');
            $isAuto = stripos($source, 'auto:') === 0 || !in_array($source, ['manual', 'imported'], true);
            if ($isAuto) {
                $autoCount++;
            } else {
                $manualCount++;
            }
        }
        Response::success([
            'memories' => array_slice($rows, $offset, $perPage),
            'total' => $total,
            'enabled_count' => $total,
            'manual_count' => $manualCount,
            'auto_count' => $autoCount,
            'page' => $page,
            'per_page' => $perPage,
            'has_more' => ($offset + $perPage) < $total,
            'embedding' => [
                'enabled' => $currentEmbeddingModel !== '',
                'model' => $currentEmbeddingModel,
                'pending_count' => $missingCount,
            ],
        ]);
        exit;
    }

    $body = chatReadJsonBody();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $content = trim((string)($body['content'] ?? ''));
        $extra = [];
        if (array_key_exists('category', $body)) {
            $extra['category'] = (string)$body['category'];
        }
        if (array_key_exists('memory_type', $body)) {
            $extra['memory_type'] = (string)$body['memory_type'];
        }
        if (array_key_exists('subject_key', $body)) {
            $extra['subject_key'] = (string)$body['subject_key'];
        }
        if (array_key_exists('stale_policy', $body)) {
            $extra['stale_policy'] = (string)$body['stale_policy'];
        }
        if (array_key_exists('observed_at', $body)) {
            $extra['observed_at'] = $body['observed_at'];
        }
        if (array_key_exists('confidence', $body)) {
            $extra['confidence'] = (float)$body['confidence'];
        }
        if (array_key_exists('expires_at', $body)) {
            $extra['expires_at'] = $body['expires_at'];
        }
        if (array_key_exists('weight', $body)) {
            $extra['weight'] = (int)$body['weight'];
        }
        $created = $memoryRepo->create($userId, $content, 'manual', $extra);
        // 同步触发 embedding 写入；未启用或失败都不影响主流程
        if (!empty($created['id'])) {
            chatTryIndexMemoryEmbeddings($settingsRepo, $memoryRepo, $userId, [$created]);
        }
        Response::success([
            'memory' => $created,
        ], '记忆已保存', [], 201);
        exit;
    }

    $memoryId = isset($_GET['id']) ? (int)$_GET['id'] : (int)($body['id'] ?? 0);
    if ($memoryId <= 0) {
        Response::error('VALIDATION_FAILED', '记忆 ID 无效', 400);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        if (!$memoryRepo->softDelete($memoryId, $userId)) {
            Response::error('NOT_FOUND', '记忆不存在或无权访问', 404);
            exit;
        }
        Response::success(['deleted' => true], '记忆已删除');
        exit;
    }

    $fields = [];
    if (array_key_exists('content', $body)) {
        $fields['content'] = (string)$body['content'];
    }
    if (array_key_exists('enabled', $body)) {
        $fields['enabled'] = !empty($body['enabled']);
    }
    if (array_key_exists('weight', $body)) {
        $fields['weight'] = (int)$body['weight'];
    }
    if (array_key_exists('category', $body)) {
        $fields['category'] = (string)$body['category'];
    }
    if (array_key_exists('memory_type', $body)) {
        $fields['memory_type'] = (string)$body['memory_type'];
    }
    if (array_key_exists('subject_key', $body)) {
        $fields['subject_key'] = (string)$body['subject_key'];
    }
    if (array_key_exists('stale_policy', $body)) {
        $fields['stale_policy'] = (string)$body['stale_policy'];
    }
    if (array_key_exists('observed_at', $body)) {
        $fields['observed_at'] = $body['observed_at'];
    }
    if (array_key_exists('confidence', $body)) {
        $fields['confidence'] = (float)$body['confidence'];
    }
    if (array_key_exists('expires_at', $body)) {
        $fields['expires_at'] = $body['expires_at'];
    }
    $updated = $memoryRepo->update($memoryId, $userId, $fields);
    if ($updated === null) {
        Response::error('NOT_FOUND', '记忆不存在或无权访问', 404);
        exit;
    }
    Response::success([
        'memory' => $updated,
    ], '记忆已更新');
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_MEMORY_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '记忆操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
