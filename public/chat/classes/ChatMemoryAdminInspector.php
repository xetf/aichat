<?php

class ChatMemoryAdminInspector {
    private PDO $chatPdo;
    private ChatSettingsRepository $settingsRepo;
    private ChatMemoryRepository $memoryRepo;
    private ?ChatMemoryClassifier $memoryClassifier;

    public function __construct(PDO $chatPdo, ?ChatMemoryClassifier $memoryClassifier = null) {
        $this->chatPdo = $chatPdo;
        $this->settingsRepo = new ChatSettingsRepository($chatPdo);
        $this->memoryRepo = new ChatMemoryRepository($chatPdo);
        $this->memoryClassifier = $memoryClassifier;
    }

    public function overview(): array {
        $settings = $this->settingsRepo->getAll(true);
        $embeddingModel = $this->embeddingModel();
        $now = app_now();
        $minConfidence = ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE;
        $eligibleSql = ChatMemoryGovernance::contextEligibilitySql(':now', ':min_confidence');
        $stmt = $this->chatPdo->prepare("SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) AS enabled,
                SUM(CASE WHEN governance_status = 'provisional' THEN 1 ELSE 0 END) AS provisional,
                SUM(CASE WHEN {$eligibleSql} THEN 1 ELSE 0 END) AS injectable,
                SUM(CASE WHEN memory_type = 'temporary_state' THEN 1 ELSE 0 END) AS temporary_state,
                SUM(CASE WHEN governance_status <> 'provisional' AND superseded_by_id <> 0 THEN 1 ELSE 0 END) AS superseded,
                SUM(CASE WHEN confidence < :min_confidence THEN 1 ELSE 0 END) AS low_confidence,
                SUM(CASE WHEN expires_at IS NOT NULL AND expires_at <> '' AND expires_at <= :now THEN 1 ELSE 0 END) AS expired,
                SUM(CASE WHEN subject_key <> '' THEN 1 ELSE 0 END) AS governed,
                SUM(CASE WHEN source IN ('manual','imported') THEN 1 ELSE 0 END) AS manual,
                SUM(CASE WHEN source NOT IN ('manual','imported') THEN 1 ELSE 0 END) AS auto,
                MAX(updated_at) AS last_updated_at
            FROM chat_memories
            WHERE deleted_at IS NULL");
        $stmt->execute([':min_confidence' => $minConfidence, ':now' => $now]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $missingEmbedding = null;
        if ($embeddingModel !== '') {
            $missingStmt = $this->chatPdo->prepare("SELECT COUNT(*) FROM chat_memories
                WHERE deleted_at IS NULL
                  AND ({$eligibleSql})
                  AND (embedding IS NULL OR embedding_model != :model OR embedding_model = '')");
            $missingStmt->execute([':min_confidence' => $minConfidence, ':now' => $now, ':model' => $embeddingModel]);
            $missingEmbedding = (int)$missingStmt->fetchColumn();
        }

        return [
            'overview' => [
                'now' => $now,
                'min_context_confidence' => $minConfidence,
                'memory_enabled' => !empty($settings['chat.memory_enabled']),
                'auto_memory_enabled' => !empty($settings['chat.auto_memory_enabled']),
                'embedding_model' => $embeddingModel,
                'missing_embedding' => $missingEmbedding,
                'total' => (int)($row['total'] ?? 0),
                'enabled' => (int)($row['enabled'] ?? 0),
                'provisional' => (int)($row['provisional'] ?? 0),
                'injectable' => (int)($row['injectable'] ?? 0),
                'temporary_state' => (int)($row['temporary_state'] ?? 0),
                'superseded' => (int)($row['superseded'] ?? 0),
                'low_confidence' => (int)($row['low_confidence'] ?? 0),
                'expired' => (int)($row['expired'] ?? 0),
                'governed' => (int)($row['governed'] ?? 0),
                'manual' => (int)($row['manual'] ?? 0),
                'auto' => (int)($row['auto'] ?? 0),
                'last_updated_at' => (string)($row['last_updated_at'] ?? ''),
            ],
            'settings' => self::memorySettings($settings),
            'model_provider' => $this->memoryProviderMeta($settings),
            'rules' => self::rules(),
        ];
    }

    public function listUsers(PDO $mainPdo, int $limit = 200): array {
        $limit = max(1, min(500, $limit));
        $stmt = $this->chatPdo->query("SELECT user_id,
                COUNT(*) AS total,
                SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) AS enabled,
                SUM(CASE WHEN governance_status = 'provisional' THEN 1 ELSE 0 END) AS provisional,
                SUM(CASE WHEN memory_type = 'temporary_state' THEN 1 ELSE 0 END) AS temporary_state,
                MAX(updated_at) AS last_memory_at
            FROM chat_memories
            WHERE deleted_at IS NULL
            GROUP BY user_id
            ORDER BY last_memory_at DESC
            LIMIT {$limit}");
        $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)($row['user_id'] ?? 0);
        }
        $users = $this->loadUsers($mainPdo, $ids);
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
                'enabled' => (int)($row['enabled'] ?? 0),
                'provisional' => (int)($row['provisional'] ?? 0),
                'temporary_state' => (int)($row['temporary_state'] ?? 0),
                'last_memory_at' => (string)($row['last_memory_at'] ?? ''),
            ];
        }
        return $out;
    }

    public function listMemories(int $userId, string $requestNow = '', int $limit = 120, int $offset = 0, array $filters = []): array {
        $userId = max(0, $userId);
        if ($userId <= 0) {
            throw new InvalidArgumentException('需要选择用户');
        }
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $requestNow = ChatContextTime::normalizeTimestamp($requestNow);
        if ($requestNow === '') {
            $requestNow = app_now();
        }

        $settings = $this->settingsRepo->getAll(true);
        $embeddingModel = $this->embeddingModel();
        $memoryLimit = max(1, min(50, (int)($settings['chat.memory_limit'] ?? 20)));
        $selected = $this->memoryRepo->listForContext($userId, $memoryLimit, $requestNow);
        $selectedIds = [];
        foreach ($selected as $row) {
            $selectedIds[(int)($row['id'] ?? 0)] = true;
        }
        $filters = self::normalizeFilters($filters);
        $query = $this->buildMemoryListQuery($userId, $requestNow, $filters, array_keys($selectedIds), $embeddingModel);
        $countStmt = $this->chatPdo->prepare('SELECT COUNT(*) FROM chat_memories WHERE ' . implode(' AND ', $query['where']));
        $countStmt->execute($query['params']);
        $total = (int)$countStmt->fetchColumn();

        $sql = "SELECT id, user_id, content, source, category, memory_type, subject_key, stale_policy, observed_at, confidence, expires_at, superseded_by_id, superseded_at, weight, origin, tokens, enabled, governance_status, governance_reason, governance_evidence, governance_model, governance_updated_at, embedding_model, embedding_dim, embedding_updated_at, (embedding IS NOT NULL) AS has_embedding, created_at, updated_at
            FROM chat_memories
            WHERE " . implode(' AND ', $query['where']) . "
            ORDER BY enabled DESC, CASE WHEN governance_status = 'provisional' THEN 1 ELSE 0 END DESC, weight DESC, updated_at DESC, id DESC
            LIMIT {$limit} OFFSET {$offset}";
        $stmt = $this->chatPdo->prepare($sql);
        $stmt->execute($query['params']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $rows = self::withEmbeddingStatus($rows, $embeddingModel);
        $items = [];
        foreach ($rows as $row) {
            $items[] = self::decorateRow($row, $requestNow, $selectedIds);
        }

        return [
            'memories' => $items,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => ($offset + $limit) < $total,
            'selected_count' => count($selected),
            'request_now' => $requestNow,
            'memory_limit' => $memoryLimit,
            'embedding_model' => $embeddingModel,
            'filters' => $filters,
        ];
    }

    public function resolveMemoryIds(int $userId, string $requestNow = '', array $filters = [], int $max = 5000): array {
        $userId = max(0, $userId);
        if ($userId <= 0) {
            throw new InvalidArgumentException('需要选择用户');
        }
        $max = max(1, min(5000, $max));
        $requestNow = ChatContextTime::normalizeTimestamp($requestNow);
        if ($requestNow === '') {
            $requestNow = app_now();
        }
        $settings = $this->settingsRepo->getAll(true);
        $memoryLimit = max(1, min(50, (int)($settings['chat.memory_limit'] ?? 20)));
        $selected = $this->memoryRepo->listForContext($userId, $memoryLimit, $requestNow);
        $selectedIds = [];
        foreach ($selected as $row) {
            $selectedIds[] = (int)($row['id'] ?? 0);
        }
        $filters = self::normalizeFilters($filters);
        $query = $this->buildMemoryListQuery($userId, $requestNow, $filters, $selectedIds, $this->embeddingModel());
        $stmt = $this->chatPdo->prepare('SELECT id FROM chat_memories WHERE ' . implode(' AND ', $query['where']) . " ORDER BY enabled DESC, CASE WHEN governance_status = 'provisional' THEN 1 ELSE 0 END DESC, weight DESC, updated_at DESC, id DESC LIMIT {$max}");
        $stmt->execute($query['params']);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function reclassifyMemoriesWithModel(int $userId, array $ids, int $maxItems = 25): array {
        $userId = max(0, $userId);
        if ($userId <= 0) {
            throw new InvalidArgumentException('需要选择用户');
        }
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $id): bool => $id > 0));
        if (empty($ids)) {
            throw new InvalidArgumentException('请选择要重算的记忆');
        }
        $maxItems = max(1, min(50, $maxItems));
        if (count($ids) > $maxItems) {
            $ids = array_slice($ids, 0, $maxItems);
        }

        $provider = $this->memoryClassifier === null ? $this->settingsRepo->getMemoryRuntimeProvider() : null;
        if ($provider === null && $this->memoryClassifier === null) {
            throw new RuntimeException('尚未配置可用的记忆提炼模型');
        }

        $rows = $this->loadMemoriesForModelReclassify($userId, $ids);
        if (empty($rows)) {
            throw new InvalidArgumentException('没有找到可重算的记忆');
        }

        $classifier = $this->memoryClassifier ?: new ChatMemoryClassifier(new ChatAIClient($provider));
        $classified = $classifier->classify($rows, ['max_items' => count($rows) * 3]);
        if (!empty($classified['error']) && empty($classified['items'])) {
            throw new RuntimeException((string)$classified['error']);
        }
        $items = is_array($classified['items'] ?? null) ? $classified['items'] : [];
        if (empty($items)) {
            throw new RuntimeException('模型没有返回可用的治理结果');
        }

        $providerMeta = is_array($classified['provider'] ?? null) ? $classified['provider'] : [];
        $model = (string)($providerMeta['model'] ?? ($provider['model'] ?? ''));
        $bySource = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sourceId = (int)($item['source_id'] ?? 0);
            if ($sourceId <= 0) {
                continue;
            }
            $bySource[$sourceId][] = $item;
        }

        $updated = 0;
        $created = 0;
        $disabled = 0;
        $skipped = 0;
        $newRows = [];
        $embeddingRows = [];
        foreach ($rows as $row) {
            $sourceId = (int)($row['id'] ?? 0);
            $sourceItems = $bySource[$sourceId] ?? [];
            if (empty($sourceItems)) {
                $skipped++;
                continue;
            }
            $updateUsed = false;
            foreach ($sourceItems as $item) {
                $action = (string)($item['action'] ?? 'update');
                if ($action === 'disable') {
                    $result = $this->memoryRepo->update($sourceId, $userId, [
                        'enabled' => false,
                        'governance_status' => 'classified',
                        'governance_reason' => (string)($item['reason'] ?? ''),
                        'governance_evidence' => (string)($item['evidence'] ?? ''),
                        'governance_model' => $model,
                    ]);
                    if ($result !== null) {
                        $disabled++;
                        $updateUsed = true;
                    }
                    continue;
                }
                $fields = [
                    'content' => (string)($item['content'] ?? $row['content']),
                    'category' => (string)($item['category'] ?? ''),
                    'memory_type' => (string)($item['memory_type'] ?? 'other'),
                    'subject_key' => (string)($item['subject_key'] ?? ''),
                    'stale_policy' => (string)($item['stale_policy'] ?? ''),
                    'observed_at' => (string)($item['observed_at'] ?? ''),
                    'confidence' => (float)($item['confidence'] ?? 0.7),
                    'expires_at' => (string)($item['expires_at'] ?? ''),
                    'enabled' => !empty($item['enabled']),
                    'governance_status' => 'classified',
                    'governance_reason' => (string)($item['reason'] ?? ''),
                    'governance_evidence' => (string)($item['evidence'] ?? ''),
                    'governance_model' => $model,
                ];
                if ($action === 'split' || $updateUsed) {
                    $newRow = $this->memoryRepo->create($userId, $fields['content'], 'imported', [
                        'category' => $fields['category'],
                        'memory_type' => $fields['memory_type'],
                        'subject_key' => $fields['subject_key'],
                        'stale_policy' => $fields['stale_policy'],
                        'observed_at' => $fields['observed_at'],
                        'confidence' => $fields['confidence'],
                        'expires_at' => $fields['expires_at'],
                        'enabled' => $fields['enabled'],
                        'governance_status' => 'classified',
                        'governance_reason' => $fields['governance_reason'],
                        'governance_evidence' => $fields['governance_evidence'],
                        'governance_model' => $model,
                        'origin' => 'reclassify:memory-' . $sourceId,
                    ]);
                    if (!empty($newRow)) {
                        if (!$fields['enabled']) {
                            $newRow = $this->memoryRepo->update((int)$newRow['id'], $userId, ['enabled' => false]) ?: $newRow;
                        }
                        $created++;
                        $newRows[] = $newRow;
                        if (!empty($fields['enabled'])) {
                            $embeddingRows[] = $newRow;
                        }
                    }
                    continue;
                }
                $result = $this->memoryRepo->update($sourceId, $userId, $fields);
                if ($result !== null) {
                    $updated++;
                    $updateUsed = true;
                    if (!empty($fields['enabled'])) {
                        $embeddingRows[] = $result;
                    }
                }
            }
        }

        return [
            'message' => '模型记忆重算完成',
            'requested' => count($ids),
            'picked' => count($rows),
            'model_items' => count($items),
            'updated' => $updated,
            'created' => $created,
            'disabled' => $disabled,
            'skipped' => $skipped,
            'new_rows' => $newRows,
            'embedding_rows' => $embeddingRows,
            'provider' => [
                'id' => (int)($provider['id'] ?? 0),
                'name' => (string)($provider['name'] ?? ''),
                'model' => $model,
            ],
        ];
    }

    public function bulkUpdateMemories(int $userId, array $ids, string $operation, array $payload = []): array {
        $userId = max(0, $userId);
        if ($userId <= 0) {
            throw new InvalidArgumentException('需要选择用户');
        }
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $id): bool => $id > 0));
        if (empty($ids)) {
            throw new InvalidArgumentException('请选择要处理的记忆');
        }
        if (count($ids) > 5000) {
            throw new InvalidArgumentException('单次最多处理 5000 条记忆');
        }

        $operation = trim($operation);
        $fields = [];
        $directSets = null;
        $directParams = [];
        $message = '';
        if ($operation === 'set_memory_type') {
            $type = ChatContextFormatter::normalizeMemoryType((string)($payload['memory_type'] ?? ''));
            $fields['memory_type'] = $type;
            $directSets = ['memory_type = :memory_type'];
            $directParams[':memory_type'] = $type;
            if ($type === 'temporary_state') {
                $expiry = ChatMemoryGovernance::resolveExpiry('temporary_state', '', '', '', null, app_now());
                $directSets[] = 'expires_at = :expires_at';
                $directSets[] = 'stale_policy = :stale_policy';
                $directParams[':expires_at'] = (string)($expiry['expires_at'] ?? '');
                $directParams[':stale_policy'] = (string)($expiry['stale_policy'] ?? 'ttl_24h');
            } else {
                $directSets[] = 'expires_at = NULL';
                $directSets[] = "stale_policy = 'stable'";
            }
            $message = '已批量调整类型';
        }
        if ($operation === 'enable') {
            $fields['enabled'] = true;
            $directSets = ['enabled = 1'];
            $message = '已批量启用';
        } elseif ($operation === 'disable') {
            $fields['enabled'] = false;
            $directSets = ['enabled = 0'];
            $message = '已批量停用';
        } elseif ($operation === 'set_weight') {
            $fields['weight'] = max(0, min(10, (int)($payload['weight'] ?? 0)));
            $directSets = ['weight = :weight'];
            $directParams[':weight'] = $fields['weight'];
            $message = '已批量调整权重';
        } elseif ($operation === 'set_memory_type') {
            $type = ChatContextFormatter::normalizeMemoryType((string)($payload['memory_type'] ?? ''));
            $fields['memory_type'] = $type;
            $message = '已批量修改类型';
        } elseif ($operation === 'set_subject_key') {
            $raw = trim((string)($payload['subject_key'] ?? ''));
            $subjectKey = $raw === '' ? '' : ChatMemoryGovernance::normalizeSubjectKey($raw);
            if ($raw !== '' && $subjectKey === '') {
                throw new InvalidArgumentException('subject_key 不在白名单内');
            }
            $fields['subject_key'] = $subjectKey;
            $message = '已批量修改主题键';
        } elseif ($operation === 'recalc_expiry') {
            $fields['expires_at'] = '';
            $message = '已批量重算过期策略';
        } elseif ($operation === 'mark_classified') {
            $fields['governance_status'] = 'classified';
            $directSets = [
                'governance_status = :governance_status',
                'superseded_by_id = 0',
                'superseded_at = NULL',
            ];
            $directParams[':governance_status'] = 'classified';
            $message = '已批量转为正式治理';
        } elseif ($operation === 'mark_provisional') {
            $fields['governance_status'] = 'provisional';
            $directSets = ['governance_status = :governance_status'];
            $directParams[':governance_status'] = 'provisional';
            $message = '已批量标记为未治理';
        } elseif ($operation === 'soft_delete') {
            $directSets = ['deleted_at = :deleted_at'];
            $directParams[':deleted_at'] = app_now();
            $message = '已批量软删除';
        } else {
            throw new InvalidArgumentException('未知批量操作');
        }

        $changed = 0;
        $notFound = 0;
        $startedTransaction = false;
        if (!$this->chatPdo->inTransaction()) {
            $this->chatPdo->beginTransaction();
            $startedTransaction = true;
        }

        try {
            if ($directSets !== null) {
                $bulk = $this->bulkDirectUpdateMemories($userId, $ids, $directSets, $directParams);
                $changed = (int)($bulk['changed'] ?? 0);
                $notFound = (int)($bulk['not_found'] ?? 0);
            } else {
                foreach ($ids as $id) {
                    $updated = $this->memoryRepo->update($id, $userId, $fields);
                    if ($updated !== null) {
                        $changed++;
                    } else {
                        $notFound++;
                    }
                }
            }
            if ($startedTransaction) {
                $this->chatPdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTransaction && $this->chatPdo->inTransaction()) {
                $this->chatPdo->rollBack();
            }
            throw $e;
        }

        return [
            'message' => $message,
            'requested' => count($ids),
            'changed' => $changed,
            'not_found' => $notFound,
        ];
    }

    private function bulkDirectUpdateMemories(int $userId, array $ids, array $setClauses, array $setParams = []): array {
        $changed = 0;
        $notFound = 0;
        $now = app_now();
        $setClauses[] = 'updated_at = :updated_at';

        foreach (array_chunk($ids, 400) as $chunkIndex => $chunk) {
            $whereParams = [':user_id' => $userId];
            $placeholders = [];
            foreach ($chunk as $i => $id) {
                $key = ':id_' . $chunkIndex . '_' . $i;
                $placeholders[] = $key;
                $whereParams[$key] = (int)$id;
            }
            if (empty($placeholders)) {
                continue;
            }

            $where = 'user_id = :user_id AND deleted_at IS NULL AND id IN (' . implode(',', $placeholders) . ')';
            $select = $this->chatPdo->prepare('SELECT id FROM chat_memories WHERE ' . $where);
            $select->execute($whereParams);
            $found = count($select->fetchAll(PDO::FETCH_COLUMN) ?: []);
            $changed += $found;
            $notFound += count($chunk) - $found;
            if ($found === 0) {
                continue;
            }

            $updateParams = $whereParams;
            foreach ($setParams as $key => $value) {
                $updateParams[$key] = $value;
            }
            $updateParams[':updated_at'] = $now;
            $stmt = $this->chatPdo->prepare('UPDATE chat_memories SET ' . implode(', ', $setClauses) . ' WHERE ' . $where);
            $stmt->execute($updateParams);
        }

        return [
            'changed' => $changed,
            'not_found' => $notFound,
        ];
    }

    private function loadMemoriesForModelReclassify(int $userId, array $ids): array {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $id): bool => $id > 0));
        if (empty($ids)) {
            return [];
        }
        $rows = [];
        foreach (array_chunk($ids, 400) as $chunkIndex => $chunk) {
            $params = [':user_id' => $userId];
            $placeholders = [];
            foreach ($chunk as $i => $id) {
                $key = ':id_' . $chunkIndex . '_' . $i;
                $placeholders[] = $key;
                $params[$key] = $id;
            }
            $stmt = $this->chatPdo->prepare("SELECT id, user_id, content, source, category, memory_type, subject_key, stale_policy, observed_at, confidence, expires_at, superseded_by_id, superseded_at, weight, origin, tokens, enabled, governance_status, governance_reason, governance_evidence, governance_model, governance_updated_at, created_at, updated_at
                FROM chat_memories
                WHERE user_id = :user_id AND deleted_at IS NULL AND id IN (" . implode(',', $placeholders) . ")
                ORDER BY updated_at DESC, id DESC");
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    public function embeddingModel(): string {
        try {
            $provider = $this->settingsRepo->getEmbeddingRuntimeProvider();
            if ($provider === null) {
                return '';
            }
            return (new ChatEmbeddingClient($provider))->getModel();
        } catch (Throwable $e) {
            return '';
        }
    }

    private function memoryProviderMeta(array $settings): array {
        $configuredId = (int)($settings['chat.memory_provider_id'] ?? 0);
        try {
            $provider = $this->settingsRepo->getMemoryRuntimeProvider();
        } catch (Throwable $e) {
            $provider = null;
        }
        if ($provider === null) {
            return [
                'configured_id' => $configuredId,
                'id' => 0,
                'name' => '',
                'model' => '',
                'source' => 'missing',
                'label' => '未配置可用记忆模型',
                'configured' => $configuredId > 0,
            ];
        }

        $id = (int)($provider['id'] ?? 0);
        $name = trim((string)($provider['name'] ?? ''));
        $model = trim((string)($provider['model'] ?? ''));
        if ($configuredId > 0 && $id === $configuredId) {
            $source = 'memory_provider';
        } elseif ($configuredId > 0) {
            $source = 'fallback_default_provider';
        } else {
            $source = 'default_provider';
        }
        return [
            'configured_id' => $configuredId,
            'id' => $id,
            'name' => $name,
            'model' => $model,
            'source' => $source,
            'label' => ($name !== '' ? $name : ('Provider #' . $id)) . ($model !== '' ? ' / ' . $model : ''),
            'configured' => $configuredId > 0,
        ];
    }

    public static function memorySettings(array $settings): array {
        return [
            'chat.memory_enabled' => !empty($settings['chat.memory_enabled']),
            'chat.memory_v2_enabled' => !empty($settings['chat.memory_v2_enabled']),
            'chat.memory_v2_read_enabled' => !empty($settings['chat.memory_v2_read_enabled']),
            'chat.memory_v2_write_enabled' => !empty($settings['chat.memory_v2_write_enabled']),
            'chat.memory_limit' => (int)($settings['chat.memory_limit'] ?? 20),
            'chat.auto_memory_enabled' => !empty($settings['chat.auto_memory_enabled']),
            'chat.auto_memory_min_new_messages' => (int)($settings['chat.auto_memory_min_new_messages'] ?? 6),
            'chat.auto_memory_max_items_per_run' => (int)($settings['chat.auto_memory_max_items_per_run'] ?? 5),
            'chat.auto_memory_quiet_seconds' => (int)($settings['chat.auto_memory_quiet_seconds'] ?? 0),
            'chat.embedding_top_k' => (int)($settings['chat.embedding_top_k'] ?? 8),
        ];
    }

    private function buildMemoryListQuery(int $userId, string $requestNow, array $filters, array $selectedIds, string $embeddingModel): array {
        $where = ['user_id = :user_id', 'deleted_at IS NULL'];
        $params = [':user_id' => $userId];
        $minConfidence = ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE;
        $eligibleSql = ChatMemoryGovernance::contextEligibilitySql(':request_now', ':min_confidence');

        if ($filters['keyword'] !== '') {
            $where[] = "(content LIKE :keyword OR category LIKE :keyword OR origin LIKE :keyword OR source LIKE :keyword OR subject_key LIKE :keyword OR governance_status LIKE :keyword)";
            $params[':keyword'] = '%' . $filters['keyword'] . '%';
        }
        if ($filters['governance_status'] !== '') {
            $where[] = 'governance_status = :governance_status';
            $params[':governance_status'] = $filters['governance_status'];
        }
        if ($filters['memory_type'] !== '') {
            $where[] = 'memory_type = :memory_type';
            $params[':memory_type'] = $filters['memory_type'];
        }
        if ($filters['subject_key'] !== '') {
            if ($filters['subject_key'] === '__none') {
                $where[] = "(subject_key IS NULL OR subject_key = '')";
            } else {
                $where[] = 'subject_key = :subject_key';
                $params[':subject_key'] = $filters['subject_key'];
            }
        }
        if ($filters['source'] === 'manual') {
            $where[] = "source = 'manual'";
        } elseif ($filters['source'] === 'imported') {
            $where[] = "source = 'imported' AND origin NOT LIKE 'auto:%'";
        } elseif ($filters['source'] === 'auto') {
            $where[] = "(origin LIKE 'auto:%' OR source NOT IN ('manual', 'imported'))";
        }
        if ($filters['embedding_status'] !== '') {
            $where[] = self::embeddingStatusSql($filters['embedding_status'], $embeddingModel, $params);
        }

        $status = $filters['status'];
        if ($status !== '') {
            if (in_array($status, ['context_eligible', 'outside_memory_limit', 'filtered'], true)) {
                $params[':min_confidence'] = $minConfidence;
                $params[':request_now'] = $requestNow;
            }
            if ($status === 'selected_for_context') {
                $where[] = self::idsCondition('id', $selectedIds, 'selected_id', $params);
            } elseif ($status === 'provisional') {
                $where[] = "governance_status = 'provisional'";
            } elseif ($status === 'context_eligible') {
                $where[] = '(' . $eligibleSql . ')';
            } elseif ($status === 'current_not_injected') {
                $where[] = self::idsCondition('id', $selectedIds, 'not_selected_id', $params, true);
            } elseif ($status === 'outside_memory_limit') {
                $where[] = '(' . $eligibleSql . ')';
                $where[] = self::idsCondition('id', $selectedIds, 'outside_selected_id', $params, true);
            } elseif ($status === 'filtered') {
                $where[] = 'NOT (' . $eligibleSql . ')';
            } elseif ($status === 'expired') {
                $where[] = "(expires_at IS NOT NULL AND expires_at <> '' AND expires_at <= :status_now)";
                $params[':status_now'] = $requestNow;
            } elseif ($status === 'low_confidence') {
                $where[] = 'confidence < :status_min_confidence';
                $params[':status_min_confidence'] = $minConfidence;
            } elseif ($status === 'superseded') {
                $where[] = "governance_status <> 'provisional' AND superseded_by_id <> 0";
            } elseif ($status === 'disabled') {
                $where[] = 'enabled = 0';
            }
        }

        return ['where' => $where, 'params' => $params];
    }

    private static function normalizeFilters(array $filters): array {
        $memoryTypes = ['stable_fact', 'preference', 'project', 'temporary_state', 'instruction', 'other'];
        $subjectKeys = array_merge(ChatMemoryGovernance::validSubjectKeys(), ['__none']);
        $statuses = ['selected_for_context', 'provisional', 'context_eligible', 'current_not_injected', 'outside_memory_limit', 'filtered', 'expired', 'low_confidence', 'superseded', 'disabled'];
        $governanceStatuses = ['provisional', 'classified'];
        $sources = ['manual', 'imported', 'auto'];
        $embeddingStatuses = ['ready', 'pending', 'stale', 'disabled'];

        $memoryType = trim((string)($filters['memory_type'] ?? ''));
        $rawGovernanceStatus = trim((string)($filters['governance_status'] ?? ''));
        $governanceStatus = in_array($rawGovernanceStatus, $governanceStatuses, true) ? $rawGovernanceStatus : '';
        $subjectKey = trim((string)($filters['subject_key'] ?? ''));
        $status = trim((string)($filters['status'] ?? ''));
        $source = trim((string)($filters['source'] ?? ''));
        $embeddingStatus = trim((string)($filters['embedding_status'] ?? ''));

        return [
            'keyword' => trim((string)($filters['keyword'] ?? '')),
            'status' => in_array($status, $statuses, true) ? $status : '',
            'governance_status' => $governanceStatus,
            'memory_type' => in_array($memoryType, $memoryTypes, true) ? $memoryType : '',
            'subject_key' => in_array($subjectKey, $subjectKeys, true) ? $subjectKey : '',
            'source' => in_array($source, $sources, true) ? $source : '',
            'embedding_status' => in_array($embeddingStatus, $embeddingStatuses, true) ? $embeddingStatus : '',
        ];
    }

    private static function idsCondition(string $column, array $ids, string $prefix, array &$params, bool $negate = false): string {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $id): bool => $id > 0));
        if (empty($ids)) {
            return $negate ? '1 = 1' : '1 = 0';
        }
        $placeholders = [];
        foreach ($ids as $i => $id) {
            $key = ':' . $prefix . '_' . $i;
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        return $column . ($negate ? ' NOT IN ' : ' IN ') . '(' . implode(',', $placeholders) . ')';
    }

    private static function embeddingStatusSql(string $status, string $embeddingModel, array &$params): string {
        if ($embeddingModel === '') {
            if ($status === 'ready') {
                return 'embedding IS NOT NULL';
            }
            if ($status === 'disabled') {
                return 'embedding IS NULL';
            }
            return '1 = 0';
        }
        if ($status === 'ready') {
            $params[':embedding_model_ready'] = $embeddingModel;
            return "embedding IS NOT NULL AND embedding_model = :embedding_model_ready";
        }
        if ($status === 'pending') {
            return 'embedding IS NULL';
        }
        if ($status === 'stale') {
            $params[':embedding_model_stale'] = $embeddingModel;
            return "embedding IS NOT NULL AND embedding_model <> :embedding_model_stale";
        }
        if ($status === 'disabled') {
            return '1 = 0';
        }
        return '1 = 1';
    }

    private static function withEmbeddingStatus(array $rows, string $currentEmbeddingModel): array {
        foreach ($rows as &$row) {
            $hasEmbedding = !empty($row['has_embedding']);
            $rowModel = (string)($row['embedding_model'] ?? '');
            if ($currentEmbeddingModel === '') {
                $row['embedding_status'] = $hasEmbedding ? 'ready' : 'disabled';
            } elseif (!$hasEmbedding) {
                $row['embedding_status'] = 'pending';
            } elseif ($rowModel === $currentEmbeddingModel) {
                $row['embedding_status'] = 'ready';
            } else {
                $row['embedding_status'] = 'stale';
            }
            unset($row['has_embedding']);
        }
        unset($row);
        return $rows;
    }

    public static function rules(): array {
        return [
            ['subject_key' => 'current_activity', 'label' => '当前活动', 'expiry' => '观察时间后 4 小时', 'policy' => 'ttl_4h', 'supersedes' => true],
            ['subject_key' => 'mood', 'label' => '心情/情绪', 'expiry' => '观察当天 23:59:59', 'policy' => 'end_of_day', 'supersedes' => true],
            ['subject_key' => 'location', 'label' => '位置', 'expiry' => '观察时间后 6 小时', 'policy' => 'ttl_6h', 'supersedes' => true],
            ['subject_key' => 'availability', 'label' => '空闲/忙碌状态', 'expiry' => '观察时间后 4 小时', 'policy' => 'ttl_4h', 'supersedes' => true],
            ['subject_key' => 'schedule', 'label' => '日程/计划', 'expiry' => '今天/明天/48 小时窗口', 'policy' => 'schedule_window', 'supersedes' => false],
            ['subject_key' => 'preference.answer_style', 'label' => '回答风格偏好', 'expiry' => '长期稳定，默认不过期', 'policy' => 'stable', 'supersedes' => true],
            ['subject_key' => '(provisional)', 'label' => '新近未治理记忆', 'expiry' => '先可用；但如果本身是已过期 temporary_state，不再当作当前记忆注入', 'policy' => 'provisional', 'supersedes' => false],
        ];
    }

    public static function decorateRow(array $row, string $requestNow, array $selectedIds): array {
        $reasons = [];
        $id = (int)($row['id'] ?? 0);
        $enabled = !empty($row['enabled']);
        $confidence = (float)($row['confidence'] ?? 0.0);
        $expiresAt = trim((string)($row['expires_at'] ?? ''));
        $supersededBy = (int)($row['superseded_by_id'] ?? 0);
        $governanceStatus = ChatMemoryRepository::normalizeGovernanceStatus((string)($row['governance_status'] ?? 'classified'));
        $isProvisional = $governanceStatus === 'provisional';
        if ($isProvisional) {
            $reasons[] = 'provisional';
        }
        if (!$enabled) {
            $reasons[] = 'disabled';
        }
        if (!$isProvisional && $supersededBy > 0) {
            $reasons[] = 'superseded';
        }
        if ($confidence < ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE) {
            $reasons[] = 'low_confidence';
        }
        if ($expiresAt !== '') {
            if (ChatMemoryGovernance::isExpired($row, $requestNow)) {
                $reasons[] = 'expired';
            }
        }
        $blockingReasons = array_values(array_diff($reasons, ['provisional']));
        $eligible = empty($blockingReasons);
        $selected = isset($selectedIds[$id]);
        if ($eligible && !$selected) {
            $reasons[] = 'outside_memory_limit';
        }
        if ($eligible && $selected) {
            $reasons[] = 'selected_for_context';
        }

        return [
            'id' => $id,
            'content' => (string)($row['content'] ?? ''),
            'source' => (string)($row['source'] ?? ''),
            'category' => (string)($row['category'] ?? ''),
            'memory_type' => (string)($row['memory_type'] ?? ''),
            'subject_key' => (string)($row['subject_key'] ?? ''),
            'stale_policy' => (string)($row['stale_policy'] ?? ''),
            'observed_at' => (string)($row['observed_at'] ?? ''),
            'confidence' => $confidence,
            'expires_at' => $expiresAt,
            'superseded_by_id' => $supersededBy,
            'superseded_at' => (string)($row['superseded_at'] ?? ''),
            'weight' => (int)($row['weight'] ?? 0),
            'origin' => (string)($row['origin'] ?? ''),
            'tokens' => (int)($row['tokens'] ?? 0),
            'enabled' => $enabled,
            'governance_status' => $governanceStatus,
            'governance_reason' => (string)($row['governance_reason'] ?? ''),
            'governance_evidence' => (string)($row['governance_evidence'] ?? ''),
            'governance_model' => (string)($row['governance_model'] ?? ''),
            'governance_updated_at' => (string)($row['governance_updated_at'] ?? ''),
            'embedding_model' => (string)($row['embedding_model'] ?? ''),
            'embedding_dim' => (int)($row['embedding_dim'] ?? 0),
            'embedding_updated_at' => (string)($row['embedding_updated_at'] ?? ''),
            'embedding_status' => (string)($row['embedding_status'] ?? ''),
            'created_at' => (string)($row['created_at'] ?? ''),
            'updated_at' => (string)($row['updated_at'] ?? ''),
            'context_eligible' => $eligible,
            'selected_for_context' => $selected,
            'filter_reasons' => $reasons,
        ];
    }

    private function loadUsers(PDO $pdo, array $ids): array {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $id): bool => $id > 0));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT id, username, display_name, role, status FROM users WHERE id IN ({$placeholders})");
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int)$row['id']] = $row;
        }
        return $out;
    }
}
