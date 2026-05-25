<?php

class ChatMemoryV2CleanupService {
    private ChatMemoryV2Store $store;
    private ChatMemoryV2SuggestionRepository $suggestions;
    private ChatMemoryV2JobRepository $jobs;
    private ChatMemoryV2ChangeLogRepository $changeLog;
    private ChatSettingsRepository $settingsRepo;

    public function __construct(
        ChatMemoryV2Store $store,
        ChatMemoryV2SuggestionRepository $suggestions,
        ?ChatMemoryV2JobRepository $jobs = null,
        ?ChatMemoryV2ChangeLogRepository $changeLog = null,
        ?ChatSettingsRepository $settingsRepo = null
    ) {
        $this->store = $store;
        $this->suggestions = $suggestions;
        $pdo = ChatMemoryV2Database::getInstance()->getPDO();
        $this->jobs = $jobs ?: new ChatMemoryV2JobRepository($pdo);
        $this->changeLog = $changeLog ?: new ChatMemoryV2ChangeLogRepository($pdo);
        $this->settingsRepo = $settingsRepo ?: new ChatSettingsRepository(ChatDatabase::getInstance()->getPDO());
    }

    public function createExactDuplicateSuggestions(int $userId, int $limit = 200): array {
        $limit = max(1, min(1000, $limit));
        $rows = $this->store->listByUser($userId, $limit, '', 0);
        $seen = [];
        $created = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || (string)($row['status'] ?? '') !== 'active') {
                continue;
            }
            $hash = ChatMemoryV2Store::contentHash((string)($row['content'] ?? ''));
            if ($hash === '') {
                continue;
            }
            if (!isset($seen[$hash])) {
                $seen[$hash] = (int)($row['id'] ?? 0);
                continue;
            }
            $this->suggestions->create($userId, 'skip', (string)($row['content'] ?? ''), [
                'target_memory_id' => (int)($row['id'] ?? 0),
                'related_memory_ids' => [$seen[$hash]],
                'confidence' => 0.95,
                'reason' => 'Exact duplicate memory content detected.',
                'source' => 'cleanup_exact_duplicate',
            ]);
            $created++;
        }
        return ['created' => $created, 'scanned' => count($rows)];
    }

    public function start(int $userId, array $options = []): array {
        if ($userId <= 0) {
            throw new InvalidArgumentException('User ID is required.');
        }
        $options = $this->cleanupOptions($options);
        $existing = $this->jobs->latestByType('semantic_cleanup');
        $existingOptions = is_array($existing) && is_array($existing['payload']['options'] ?? null)
            ? $this->cleanupOptions($existing['payload']['options'])
            : [];
        if (is_array($existing)
            && (string)($existing['status'] ?? '') === 'running'
            && (int)(($existing['payload']['user_id'] ?? 0)) === $userId
            && $this->scopeKey($existingOptions) === $this->scopeKey($options)
        ) {
            return $existing;
        }
        return $this->jobs->create('semantic_cleanup', [
            'user_id' => $userId,
            'options' => $options,
            'phase' => 'pending',
            'created_by' => 'admin',
        ]);
    }

    public function runJob(int $jobId, int $stepLimit = 12): array {
        $job = $this->jobs->find($jobId);
        if (!is_array($job)) {
            throw new InvalidArgumentException('Cleanup job not found.');
        }
        if ((string)($job['job_type'] ?? '') !== 'semantic_cleanup') {
            throw new InvalidArgumentException('Unsupported job type.');
        }
        $status = (string)($job['status'] ?? 'pending');
        if (in_array($status, ['completed', 'failed', 'cancelled'], true)) {
            return $job;
        }
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $result = is_array($job['result'] ?? null) ? $job['result'] : [];
        $userId = (int)($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            return $this->jobs->updateJob((int)$job['id'], [
                'status' => 'failed',
                'error_message' => 'Cleanup job has no user_id.',
                'result' => $this->progressResult($result, ['phase' => 'failed']),
            ]) ?: $job;
        }

        $cancelled = $this->jobs->find((int)$job['id']);
        if (is_array($cancelled) && (string)($cancelled['status'] ?? '') === 'cancelled') {
            return $cancelled;
        }

        $options = $this->cleanupOptions(is_array($payload['options'] ?? null) ? $payload['options'] : []);
        if (empty($result['initialized'])) {
            $result = $this->initializeJob($userId, $options, 1);
            $job = $this->jobs->updateJob((int)$job['id'], [
                'status' => 'running',
                'payload' => array_merge($payload, ['phase' => 'processing']),
                'result' => $result,
            ]) ?: $job;
        }

        $result = is_array($job['result'] ?? null) ? $job['result'] : $result;
        $clusters = is_array($result['clusters'] ?? null) ? $result['clusters'] : [];
        $processed = is_array($result['processed_cluster_hashes'] ?? null) ? $result['processed_cluster_hashes'] : [];
        $processedMap = array_fill_keys(array_map('strval', $processed), true);
        $stepLimit = max(1, min(50, $stepLimit));
        $steps = 0;

        foreach ($clusters as $cluster) {
            if ($steps >= $stepLimit) {
                break;
            }
            if (!is_array($cluster)) {
                continue;
            }
            $hash = (string)($cluster['cluster_hash'] ?? '');
            if ($hash === '' || isset($processedMap[$hash])) {
                continue;
            }
            $result = $this->processCluster($userId, $cluster, $result, $options, (int)$job['id']);
            $processedMap[$hash] = true;
            $steps++;
            $fresh = $this->jobs->find((int)$job['id']);
            if (is_array($fresh) && (string)($fresh['status'] ?? '') === 'cancelled') {
                return $fresh;
            }
        }

        $result['processed_cluster_hashes'] = array_keys($processedMap);
        $result['processed_clusters'] = count($result['processed_cluster_hashes']);
        $result['total_processed_clusters'] = (int)($result['total_processed_clusters'] ?? 0);
        $result['progress'] = $this->progress($result);
        $nextStatus = ((int)($result['processed_clusters'] ?? 0) >= (int)($result['total_clusters'] ?? 0)) ? 'completed' : 'running';
        if ($nextStatus === 'completed') {
            $round = (int)($result['round'] ?? 1);
            $maxRounds = (int)($result['max_rounds'] ?? 1);
            $appliedThisRound = (int)($result['auto_applied_this_round'] ?? 0);
            if ($round < $maxRounds && $appliedThisRound > 0) {
                $nextRound = $this->initializeJob($userId, $options, $round + 1);
                $nextRound['total_processed_clusters'] = (int)($result['total_processed_clusters'] ?? 0) + (int)($result['processed_clusters'] ?? 0);
                $nextRound['total_auto_applied'] = (int)($result['total_auto_applied'] ?? 0) + $appliedThisRound;
                $nextRound['total_pending_review'] = (int)($result['total_pending_review'] ?? 0) + (int)($result['pending_review'] ?? 0);
                $nextRound['total_skipped'] = (int)($result['total_skipped'] ?? 0) + (int)($result['skipped'] ?? 0);
                $nextRound['total_failed'] = (int)($result['total_failed'] ?? 0) + (int)($result['failed'] ?? 0);
                $nextRound['previous_rounds'][] = [
                    'round' => $round,
                    'snapshot_hash' => (string)($result['snapshot_hash'] ?? ''),
                    'total_clusters' => (int)($result['total_clusters'] ?? 0),
                    'auto_applied' => $appliedThisRound,
                    'pending_review' => (int)($result['pending_review'] ?? 0),
                    'skipped' => (int)($result['skipped'] ?? 0),
                    'failed' => (int)($result['failed'] ?? 0),
                ];
                $result = $nextRound;
                $nextStatus = (int)($result['total_clusters'] ?? 0) > 0 ? 'running' : 'completed';
            }
        }
        $result['phase'] = $nextStatus === 'completed' ? 'completed' : 'processing';

        return $this->jobs->updateJob((int)$job['id'], [
            'status' => $nextStatus,
            'result' => $result,
            'payload' => array_merge($payload, ['phase' => $result['phase']]),
        ]) ?: $job;
    }

    public function latest(): ?array {
        return $this->jobs->latestByType('semantic_cleanup');
    }

    public function cancel(int $jobId): ?array {
        return $this->jobs->cancel($jobId);
    }

    public function applySuggestion(int $userId, int $suggestionId, bool $force = false): array {
        $suggestion = $this->suggestions->find($suggestionId, $userId);
        if (!is_array($suggestion)) {
            throw new InvalidArgumentException('Suggestion not found.');
        }
        $threshold = $this->floatSetting('chat.memory_v2_auto_apply_threshold', 0.88);
        $apply = new ChatMemoryV2SuggestionApplyService($this->store, $this->suggestions, $this->changeLog, $threshold, $this->settingsRepo);
        $result = $apply->apply($suggestion, ['force' => $force]);
        if ((string)($result['status'] ?? '') === 'applied' && is_array($result['memory'] ?? null)) {
            $review = new ChatMemoryV2SemanticReviewService($this->store, $this->suggestions, $this->changeLog, $this->settingsRepo);
            $review->indexMemoryIfPossible($userId, [$result['memory']]);
        }
        return $result;
    }

    public function rejectSuggestion(int $userId, int $suggestionId): array {
        $updated = $this->suggestions->markStatus($suggestionId, $userId, 'rejected');
        if (!is_array($updated)) {
            throw new InvalidArgumentException('Suggestion not found.');
        }
        $this->changeLog->record($userId, 'suggestion_reject', (int)($updated['target_memory_id'] ?? 0), $suggestionId, $updated, $updated, ['source' => 'admin']);
        return $updated;
    }

    private function initializeJob(int $userId, array $options, int $round): array {
        $embeddingModel = $this->embeddingModel($userId);
        $statuses = $this->cleanupStatuses($options);
        $rows = $this->store->listForCleanup($userId, $embeddingModel, 10000, $statuses);
        $snapshot = [];
        foreach ($rows as $row) {
            $snapshot[] = [
                'id' => (int)($row['id'] ?? 0),
                'hash' => ChatMemoryV2Store::contentHash((string)($row['content'] ?? '')),
                'status' => (string)($row['status'] ?? ''),
                'updated_at' => (string)($row['updated_at'] ?? ''),
            ];
        }
        $diagnostics = [];
        $clusters = $this->buildClusters($rows, $options, $diagnostics);
        return [
            'initialized' => true,
            'phase' => 'processing',
            'round' => max(1, $round),
            'max_rounds' => (int)$options['max_rounds'],
            'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'embedding_model' => $embeddingModel,
            'scope' => (string)($options['scope'] ?? 'active'),
            'scope_label' => $this->scopeLabel($statuses),
            'statuses' => $statuses,
            'diagnostics' => $diagnostics,
            'total_memories' => count($rows),
            'total_clusters' => count($clusters),
            'processed_clusters' => 0,
            'total_processed_clusters' => 0,
            'processed_cluster_hashes' => [],
            'auto_applied' => 0,
            'auto_applied_this_round' => 0,
            'total_auto_applied' => 0,
            'total_pending_review' => 0,
            'total_skipped' => 0,
            'total_failed' => 0,
            'pending_review' => 0,
            'skipped' => 0,
            'failed' => 0,
            'suggestions_created' => 0,
            'clusters' => $clusters,
            'recent_skips' => [],
            'recent_errors' => [],
            'previous_rounds' => [],
            'progress' => 0,
        ];
    }

    private function buildClusters(array $rows, array $options, array &$diagnostics): array {
        $strong = (float)$options['strong_threshold'];
        $medium = (float)$options['medium_threshold'];
        $limit = (int)$options['cluster_limit'];
        $total = count($rows);
        $clusters = [];
        $seenPairs = [];

        $byHash = [];
        $vectors = [];
        foreach ($rows as $row) {
            $hash = ChatMemoryV2Store::contentHash((string)($row['content'] ?? ''));
            if ($hash !== '') {
                $byHash[$hash][] = $row;
            }
            $bytes = (string)($row['embedding'] ?? '');
            if ($bytes !== '') {
                $vec = ChatEmbeddingClient::unpack($bytes);
                if (!empty($vec)) {
                    $vectors[] = ['row' => $row, 'vector' => $vec];
                }
            }
        }
        $exactDuplicateGroups = 0;
        $exactDuplicateRows = 0;
        foreach ($byHash as $hash => $items) {
            if (count($items) < 2) {
                continue;
            }
            $exactDuplicateGroups++;
            $exactDuplicateRows += count($items);
            $ids = array_values(array_filter(array_map(static fn(array $row): int => (int)($row['id'] ?? 0), $items)));
            sort($ids);
            $clusters[] = [
                'cluster_hash' => 'exact:' . hash('sha256', implode(',', $ids)),
                'kind' => 'exact_duplicate',
                'score' => 1.0,
                'memory_ids' => array_slice($ids, 0, $limit),
            ];
        }

        $semanticPairsMedium = 0;
        $semanticPairsStrong = 0;
        $maxSimilarity = null;
        $count = count($vectors);
        for ($i = 0; $i < $count; $i++) {
            $baseId = (int)($vectors[$i]['row']['id'] ?? 0);
            if ($baseId <= 0) {
                continue;
            }
            $members = [$baseId => ['id' => $baseId, 'score' => 1.0]];
            $maxPairScore = 0.0;
            for ($j = $i + 1; $j < $count; $j++) {
                $otherId = (int)($vectors[$j]['row']['id'] ?? 0);
                if ($otherId <= 0) {
                    continue;
                }
                $score = ChatEmbeddingClient::cosine($vectors[$i]['vector'], $vectors[$j]['vector']);
                if ($score < 0) {
                    continue;
                }
                if ($maxSimilarity === null || $score > $maxSimilarity) {
                    $maxSimilarity = $score;
                }
                if ($score < $medium) {
                    continue;
                }
                $semanticPairsMedium++;
                if ($score >= $strong) {
                    $semanticPairsStrong++;
                }
                $members[$otherId] = ['id' => $otherId, 'score' => $score];
                $maxPairScore = max($maxPairScore, $score);
            }
            if (count($members) < 2) {
                continue;
            }
            uasort($members, static function (array $a, array $b): int {
                return ((float)$b['score']) <=> ((float)$a['score']);
            });
            $ids = array_slice(array_keys($members), 0, $limit);
            sort($ids);
            $key = implode(',', $ids);
            if (isset($seenPairs[$key])) {
                continue;
            }
            $seenPairs[$key] = true;
            $clusters[] = [
                'cluster_hash' => 'semantic:' . hash('sha256', $key),
                'kind' => 'semantic_similar',
                'score' => $maxPairScore,
                'memory_ids' => $ids,
                'strong' => $maxPairScore >= $strong,
            ];
        }

        usort($clusters, static function (array $a, array $b): int {
            return ((float)($b['score'] ?? 0.0)) <=> ((float)($a['score'] ?? 0.0));
        });
        $diagnostics = [
            'total_memories' => $total,
            'with_embeddings' => $count,
            'without_embeddings' => max(0, $total - $count),
            'embedding_coverage' => $total > 0 ? round(($count / $total) * 100, 1) : 0.0,
            'exact_duplicate_groups' => $exactDuplicateGroups,
            'exact_duplicate_rows' => $exactDuplicateRows,
            'semantic_pairs_medium' => $semanticPairsMedium,
            'semantic_pairs_strong' => $semanticPairsStrong,
            'max_similarity' => $maxSimilarity === null ? null : round($maxSimilarity, 4),
            'medium_threshold' => $medium,
            'strong_threshold' => $strong,
        ];
        return array_slice($clusters, 0, 1000);
    }

    private function processCluster(int $userId, array $cluster, array $result, array $options, int $jobId): array {
        $ids = array_values(array_filter(array_map('intval', $cluster['memory_ids'] ?? []), static fn(int $id): bool => $id > 0));
        if (count($ids) < 2) {
            return $result;
        }
        $statuses = $this->cleanupStatuses($options);
        $rows = [];
        foreach ($ids as $id) {
            $row = $this->store->findForUser($id, $userId);
            if (is_array($row) && in_array((string)($row['status'] ?? ''), $statuses, true)) {
                $rows[] = $row;
            }
        }
        if (count($rows) < 2) {
            $result['skipped'] = (int)($result['skipped'] ?? 0) + 1;
            $result = $this->appendRecentSkip($result, 'CLUSTER_MEMORIES_CHANGED', '簇内可处理记忆已少于 2 条，可能已被上一轮归档或改动。', $ids);
            return $result;
        }

        usort($rows, static function (array $a, array $b): int {
            $ia = (int)($a['importance'] ?? 0);
            $ib = (int)($b['importance'] ?? 0);
            if ($ia !== $ib) {
                return $ib <=> $ia;
            }
            return strcmp((string)($b['updated_at'] ?? ''), (string)($a['updated_at'] ?? ''));
        });
        $primary = $rows[0];
        $primaryId = (int)($primary['id'] ?? 0);
        $duplicate = $rows[1];
        $duplicateId = (int)($duplicate['id'] ?? 0);
        $clusterHash = (string)($cluster['cluster_hash'] ?? '');
        if ($clusterHash !== '' && $this->hasSuggestionForCluster($userId, $clusterHash)) {
            $result['skipped'] = (int)($result['skipped'] ?? 0) + 1;
            $result = $this->appendRecentSkip($result, 'SUGGESTION_EXISTS', '这个相似簇已经生成过清洗建议，本轮跳过以避免重复处理。', $ids);
            return $result;
        }
        $relatedIds = array_values(array_filter(array_map(static fn(array $row): int => (int)($row['id'] ?? 0), [$primary])));
        $confidence = max(0.5, min(0.99, (float)($cluster['score'] ?? 0.8)));
        $reason = 'Semantic cleanup cluster ' . (string)($cluster['cluster_hash'] ?? '') . ' found similar memories.';
        $action = $confidence >= (float)$options['strong_threshold'] ? 'archive' : 'merge';
        $suggestion = $this->suggestions->create($userId, $action, (string)($primary['content'] ?? ''), [
            'target_memory_id' => $duplicateId,
            'related_memory_ids' => $relatedIds,
            'confidence' => $confidence,
            'reason' => $reason,
            'source' => 'semantic_cleanup',
            'payload' => [
                'job_id' => $jobId,
                'scope' => (string)($options['scope'] ?? 'active'),
                'statuses' => $statuses,
                'cluster_hash' => $clusterHash,
                'cluster' => $cluster,
                'cluster_items' => array_map(static function (array $row): array {
                    return [
                        'id' => (int)($row['id'] ?? 0),
                        'content' => (string)($row['content'] ?? ''),
                        'status' => (string)($row['status'] ?? ''),
                        'kind' => (string)($row['kind'] ?? ''),
                    ];
                }, $rows),
            ],
        ]);
        $result['suggestions_created'] = (int)($result['suggestions_created'] ?? 0) + 1;

        $apply = $this->applySuggestion($userId, (int)($suggestion['id'] ?? 0));
        if ((string)($apply['status'] ?? '') === 'skipped') {
            $result['skipped'] = (int)($result['skipped'] ?? 0) + 1;
            $result = $this->appendRecentSkip($result, (string)($apply['code'] ?? 'SUGGESTION_SKIPPED'), (string)($apply['message'] ?? 'Suggestion skipped.'), $ids);
        } elseif ((string)($apply['status'] ?? '') === 'applied') {
            $result['auto_applied'] = (int)($result['auto_applied'] ?? 0) + 1;
            $result['auto_applied_this_round'] = (int)($result['auto_applied_this_round'] ?? 0) + 1;
        } elseif ((string)($apply['status'] ?? '') === 'pending_review') {
            $result['pending_review'] = (int)($result['pending_review'] ?? 0) + 1;
        } else {
            $result['failed'] = (int)($result['failed'] ?? 0) + 1;
        }
        return $result;
    }

    private function appendRecentSkip(array $result, string $code, string $message, array $ids = []): array {
        $items = is_array($result['recent_skips'] ?? null) ? $result['recent_skips'] : [];
        $items[] = [
            'code' => trim($code) !== '' ? trim($code) : 'SKIPPED',
            'message' => trim($message) !== '' ? trim($message) : 'Skipped.',
            'memory_ids' => array_values(array_slice(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0), 0, 8)),
            'time' => app_now(),
        ];
        $result['recent_skips'] = array_slice($items, -8);
        return $result;
    }

    private function hasSuggestionForCluster(int $userId, string $clusterHash): bool {
        if ($userId <= 0 || $clusterHash === '') {
            return false;
        }
        foreach ($this->suggestions->listBySource($userId, 'semantic_cleanup', 2000) as $suggestion) {
            $payload = is_array($suggestion['payload'] ?? null) ? $suggestion['payload'] : [];
            if ((string)($payload['cluster_hash'] ?? '') === $clusterHash) {
                return true;
            }
        }
        return false;
    }

    private function cleanupOptions(array $options): array {
        $statuses = $this->normalizeCleanupStatuses($options['statuses'] ?? null, (string)($options['scope'] ?? ($options['status_scope'] ?? 'active')));
        return [
            'max_rounds' => max(1, min(10, (int)($options['max_rounds'] ?? $this->intSetting('chat.memory_v2_cleanup_max_rounds', 3)))),
            'strong_threshold' => max(0.0, min(1.0, (float)($options['strong_threshold'] ?? $this->floatSetting('chat.memory_v2_cleanup_strong_threshold', 0.92)))),
            'medium_threshold' => max(0.0, min(1.0, (float)($options['medium_threshold'] ?? $this->floatSetting('chat.memory_v2_cleanup_medium_threshold', 0.82)))),
            'cluster_limit' => max(2, min(20, (int)($options['cluster_limit'] ?? $this->intSetting('chat.memory_v2_cleanup_cluster_limit', 8)))),
            'scope' => $this->scopeFromStatuses($statuses),
            'statuses' => $statuses,
        ];
    }

    private function normalizeCleanupStatuses($rawStatuses, string $scope): array {
        $allowed = ['active', 'pending', 'archived'];
        $statuses = [];
        if (is_array($rawStatuses)) {
            $statuses = array_map(static fn($status): string => strtolower(trim((string)$status)), $rawStatuses);
        } elseif (is_string($rawStatuses) && trim($rawStatuses) !== '') {
            $statuses = array_map(static fn(string $status): string => strtolower(trim($status)), explode(',', $rawStatuses));
        }
        $statuses = array_values(array_intersect($statuses, $allowed));
        if (!empty($statuses)) {
            return array_values(array_unique($statuses));
        }

        $scope = strtolower(trim($scope));
        if (in_array($scope, ['migration_pending', 'pending'], true)) {
            return ['pending'];
        }
        if (in_array($scope, ['disabled', 'archived'], true)) {
            return ['archived'];
        }
        return ['active'];
    }

    private function cleanupStatuses(array $options): array {
        return $this->normalizeCleanupStatuses($options['statuses'] ?? null, (string)($options['scope'] ?? 'active'));
    }

    private function scopeFromStatuses(array $statuses): string {
        $key = $this->scopeKey(['statuses' => $statuses]);
        if ($key === 'pending') {
            return 'migration_pending';
        }
        if ($key === 'archived') {
            return 'disabled';
        }
        if ($key === 'active') {
            return 'active';
        }
        return 'custom';
    }

    private function scopeKey(array $options): string {
        $statuses = $this->cleanupStatuses($options);
        sort($statuses);
        return implode(',', $statuses);
    }

    private function scopeLabel(array $statuses): string {
        $key = $this->scopeKey(['statuses' => $statuses]);
        if ($key === 'pending') {
            return '迁移待处理';
        }
        if ($key === 'archived') {
            return '已停用';
        }
        if ($key === 'active') {
            return '长期记忆';
        }
        return implode(',', $statuses);
    }

    private function progressResult(array $result, array $patch = []): array {
        $result = array_merge($result, $patch);
        $result['progress'] = $this->progress($result);
        return $result;
    }

    private function progress(array $result): float {
        $total = max(0, (int)($result['total_clusters'] ?? 0));
        if ($total <= 0) {
            return 100.0;
        }
        return min(100.0, round(((int)($result['processed_clusters'] ?? 0) / $total) * 100, 1));
    }

    private function embeddingModel(int $userId = 0): string {
        try {
            $provider = method_exists($this->settingsRepo, 'getEmbeddingRuntimeProviderForUser') && $userId > 0
                ? $this->settingsRepo->getEmbeddingRuntimeProviderForUser($userId)
                : $this->settingsRepo->getEmbeddingRuntimeProvider();
            if ($provider === null) {
                $provider = $this->settingsRepo->getEmbeddingRuntimeProvider();
            }
            if ($provider === null) {
                return '';
            }
            return (new ChatEmbeddingClient($provider))->getModel();
        } catch (Throwable $e) {
            return '';
        }
    }

    private function floatSetting(string $key, float $default): float {
        $settings = $this->settingsRepo->getAll(true);
        return array_key_exists($key, $settings) ? (float)$settings[$key] : $default;
    }

    private function intSetting(string $key, int $default): int {
        $settings = $this->settingsRepo->getAll(true);
        return array_key_exists($key, $settings) ? (int)$settings[$key] : $default;
    }
}
