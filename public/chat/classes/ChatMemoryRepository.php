<?php

class ChatMemoryRepository {
    private PDO $pdo;
    private static bool $schemaChecked = false;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureGovernanceSchema();
    }

    public function countByUser(int $userId): int {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM chat_memories WHERE user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([':user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    }

    /** 返回全局分组统计：total / enabled / manual / auto */
    public function countGroupedByUser(int $userId): array {
        $stmt = $this->pdo->prepare("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) AS enabled,
            SUM(CASE WHEN source IN ('manual','imported') THEN 1 ELSE 0 END) AS manual,
            SUM(CASE WHEN source NOT IN ('manual','imported') THEN 1 ELSE 0 END) AS auto
            FROM chat_memories WHERE user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: ['total' => 0, 'enabled' => 0, 'manual' => 0, 'auto' => 0];
    }

    public function listByUser(int $userId, int $limit = 200, string $currentEmbeddingModel = '', int $offset = 0): array {
        $limit = max(1, min($limit, 10000));
        $offset = max(0, $offset);
        $stmt = $this->pdo->prepare("SELECT id, user_id, content, source, category, memory_type, subject_key, stale_policy, observed_at, confidence, expires_at, superseded_by_id, superseded_at, weight, origin, tokens, enabled, governance_status, governance_reason, governance_evidence, governance_model, governance_updated_at, embedding_model, embedding_dim, embedding_updated_at, (embedding IS NOT NULL) AS has_embedding, created_at, updated_at
            FROM chat_memories
            WHERE user_id = :user_id AND deleted_at IS NULL
            ORDER BY enabled DESC, weight DESC, updated_at DESC, id DESC
            LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute([':user_id' => $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // 注入 embedding_status：
        //   - 未配置 embedding 提供商（currentModel='' ）→ 'disabled'
        //   - embedding 为空 → 'pending'
        //   - embedding_model 与当前 model 一致 → 'ready'
        //   - 其它 → 'stale'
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

    public function listForContext(int $userId, int $limit = 20, string $baseTime = ''): array {
        $limit = max(1, min($limit, 50));
        $now = ChatContextTime::normalizeTimestamp($baseTime);
        if ($now === '') {
            $now = app_now();
        }
        // 注入优先级：weight DESC → updated_at DESC。用户能手动置顶重要记忆。
        $eligibleSql = ChatMemoryGovernance::contextEligibilitySql(':now', ':min_confidence');
        $stmt = $this->pdo->prepare("SELECT id, content, category, memory_type, subject_key, stale_policy, observed_at, confidence, expires_at, superseded_by_id, superseded_at, weight, governance_status, governance_reason, governance_evidence, governance_model, governance_updated_at, created_at, updated_at
            FROM chat_memories
            WHERE user_id = :user_id AND deleted_at IS NULL
                AND ({$eligibleSql})
            ORDER BY CASE WHEN governance_status = 'provisional' THEN 1 ELSE 0 END DESC, weight DESC, updated_at DESC, id DESC
            LIMIT {$limit}");
        $stmt->execute([':user_id' => $userId, ':min_confidence' => ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE, ':now' => $now]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function create(int $userId, string $content, string $source = 'manual', array $extra = []): array {
        $content = $this->normalizeContent($content);
        $source = trim($source) !== '' ? trim($source) : 'manual';
        $category = isset($extra['category']) ? $this->normalizeCategory((string)$extra['category']) : '';
        $governanceStatus = self::normalizeGovernanceStatus((string)($extra['governance_status'] ?? 'classified'));
        $isProvisional = $governanceStatus === 'provisional';
        $rawMemoryType = isset($extra['memory_type']) ? trim((string)$extra['memory_type']) : '';
        $memoryType = $rawMemoryType !== ''
            ? $this->normalizeMemoryType($rawMemoryType)
            : ChatContextFormatter::inferMemoryType($content, $category);
        if ($memoryType === 'other' && $rawMemoryType === '') {
            $memoryType = ChatContextFormatter::inferMemoryType($content, $category);
        }
        $rawSubjectKey = isset($extra['subject_key']) ? trim((string)$extra['subject_key']) : '';
        $subjectKey = ChatMemoryGovernance::normalizeSubjectKey($rawSubjectKey);
        if ($subjectKey === '') {
            $subjectKey = ChatMemoryGovernance::inferSubjectKey($content, $category, $memoryType);
        }
        if (!$isProvisional && ChatMemoryGovernance::shouldTreatAsTemporary($content, $category, $memoryType, $subjectKey)) {
            $memoryType = 'temporary_state';
        }
        $confidence = isset($extra['confidence']) ? max(0.0, min(1.0, (float)$extra['confidence'])) : 0.7;
        $observedAt = array_key_exists('observed_at', $extra) && trim((string)$extra['observed_at']) !== ''
            ? ChatContextTime::normalizeTimestamp((string)$extra['observed_at'])
            : null;
        $rawExpiresAt = array_key_exists('expires_at', $extra) ? trim((string)$extra['expires_at']) : '';
        $expiry = $isProvisional
            ? ['expires_at' => $rawExpiresAt !== '' ? ChatContextTime::normalizeTimestamp($rawExpiresAt) : null, 'stale_policy' => 'manual']
            : ChatMemoryGovernance::resolveExpiry($memoryType, $subjectKey, $content, $category, $rawExpiresAt, $observedAt ?? '');
        $expiresAt = $expiry['expires_at'];
        $stalePolicy = isset($extra['stale_policy'])
            ? ChatMemoryGovernance::normalizeStalePolicy((string)$extra['stale_policy'])
            : '';
        if ($stalePolicy === '') {
            $stalePolicy = (string)$expiry['stale_policy'];
        }
        $governanceReason = isset($extra['governance_reason']) ? self::normalizeGovernanceText((string)$extra['governance_reason'], 600) : '';
        $governanceEvidence = isset($extra['governance_evidence']) ? self::normalizeGovernanceText((string)$extra['governance_evidence'], 800) : '';
        $governanceModel = isset($extra['governance_model']) ? self::normalizeGovernanceText((string)$extra['governance_model'], 120) : '';
        $governanceUpdatedAt = ($governanceReason !== '' || $governanceEvidence !== '' || $governanceModel !== '')
            ? app_now()
            : null;
        $weight = isset($extra['weight']) ? max(0, min(10, (int)$extra['weight'])) : 0;
        $origin = isset($extra['origin']) ? trim((string)$extra['origin']) : $source;
        $tokens = $this->estimateTokens($content);

        // 去重：同一用户下完全相同的 content 不重复入库；自动记忆命中旧内容时刷新为未治理，保证连续体验优先。
        $existing = $this->findByContent($userId, $content);
        if ($existing !== null) {
            if ($isProvisional && self::normalizeGovernanceStatus((string)($existing['governance_status'] ?? 'classified')) !== 'provisional') {
                $refresh = [
                    'governance_status' => 'provisional',
                    'enabled' => true,
                    'confidence' => $confidence,
                    'observed_at' => $observedAt ?? '',
                    'stale_policy' => $stalePolicy,
                    'expires_at' => $expiresAt ?? '',
                    'governance_reason' => $governanceReason,
                    'governance_evidence' => $governanceEvidence,
                    'governance_model' => $governanceModel,
                ];
                if ($rawMemoryType !== '') {
                    $refresh['memory_type'] = $memoryType;
                }
                if ($subjectKey !== '') {
                    $refresh['subject_key'] = $subjectKey;
                }
                return $this->update((int)$existing['id'], $userId, $refresh) ?: $existing;
            }
            return $existing;
        }

        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT INTO chat_memories (user_id, content, source, category, memory_type, subject_key, stale_policy, observed_at, confidence, expires_at, weight, origin, tokens, enabled, governance_status, governance_reason, governance_evidence, governance_model, governance_updated_at, created_at, updated_at)
            VALUES (:user_id, :content, :source, :category, :memory_type, :subject_key, :stale_policy, :observed_at, :confidence, :expires_at, :weight, :origin, :tokens, 1, :governance_status, :governance_reason, :governance_evidence, :governance_model, :governance_updated_at, :created_at, :updated_at)");
        $stmt->execute([
            ':user_id' => $userId,
            ':content' => $content,
            ':source' => $source,
            ':category' => $category,
            ':memory_type' => $memoryType,
            ':subject_key' => $subjectKey,
            ':stale_policy' => $stalePolicy,
            ':observed_at' => $observedAt,
            ':confidence' => $confidence,
            ':expires_at' => $expiresAt,
            ':weight' => $weight,
            ':origin' => $origin,
            ':tokens' => $tokens,
            ':governance_status' => $governanceStatus,
            ':governance_reason' => $governanceReason,
            ':governance_evidence' => $governanceEvidence,
            ':governance_model' => $governanceModel,
            ':governance_updated_at' => $governanceUpdatedAt,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $created = $this->findForUser((int)$this->pdo->lastInsertId(), $userId) ?: [];
        if (!$isProvisional && !empty($created['id']) && $subjectKey !== '' && ChatMemoryGovernance::shouldSupersedeSubject($subjectKey)) {
            $this->supersedeOlderSubjectMemories($userId, $subjectKey, (int)$created['id']);
            $created = $this->findForUser((int)$created['id'], $userId) ?: $created;
        }
        return $created;
    }

    /**
     * 批量创建记忆（用于导入 / AI 提炼）。返回 [created、skipped] 计数。
     * 每个 item: { content: string, category?: string, weight?: int }
     */
    public function bulkCreate(int $userId, array $items, string $origin): array {
        $created = 0;
        $skipped = 0;
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $content = isset($item['content']) ? (string)$item['content'] : '';
            try {
                $extra = [
                    'category' => $item['category'] ?? '',
                    'confidence' => $item['confidence'] ?? 0.7,
                    'weight' => $item['weight'] ?? 0,
                    'origin' => $origin,
                ];
                if (array_key_exists('governance_status', $item)) {
                    $extra['governance_status'] = $item['governance_status'];
                }
                if (array_key_exists('governance_reason', $item)) {
                    $extra['governance_reason'] = $item['governance_reason'];
                }
                if (array_key_exists('governance_evidence', $item)) {
                    $extra['governance_evidence'] = $item['governance_evidence'];
                }
                if (array_key_exists('governance_model', $item)) {
                    $extra['governance_model'] = $item['governance_model'];
                }
                if (array_key_exists('subject_key', $item) && trim((string)$item['subject_key']) !== '') {
                    $extra['subject_key'] = $item['subject_key'];
                }
                if (array_key_exists('stale_policy', $item) && trim((string)$item['stale_policy']) !== '') {
                    $extra['stale_policy'] = $item['stale_policy'];
                }
                if (array_key_exists('observed_at', $item) && trim((string)$item['observed_at']) !== '') {
                    $extra['observed_at'] = $item['observed_at'];
                }
                if (array_key_exists('memory_type', $item) && trim((string)$item['memory_type']) !== '') {
                    $extra['memory_type'] = $item['memory_type'];
                }
                if (array_key_exists('expires_at', $item) && trim((string)$item['expires_at']) !== '') {
                    $extra['expires_at'] = $item['expires_at'];
                }
                $row = $this->create($userId, $content, 'imported', $extra);
                if (array_key_exists('enabled', $item) && empty($item['enabled']) && !empty($row['id'])) {
                    $row = $this->update((int)$row['id'], $userId, ['enabled' => false]) ?: $row;
                }
                if (!empty($row)) {
                    // 如果是去重命中的现存记忆，origin 不同不是重点，计为 skipped
                    if (isset($row['origin']) && $row['origin'] !== $origin) {
                        $skipped++;
                    } else {
                        $created++;
                        $rows[] = $row;
                    }
                }
            } catch (InvalidArgumentException $e) {
                $skipped++;
            }
        }
        return ['created' => $created, 'skipped' => $skipped, 'rows' => $rows];
    }

    public function findByContent(int $userId, string $content): ?array {
        $stmt = $this->pdo->prepare("SELECT id, user_id, content, source, category, memory_type, subject_key, stale_policy, observed_at, confidence, expires_at, superseded_by_id, superseded_at, weight, origin, tokens, enabled, governance_status, governance_reason, governance_evidence, governance_model, governance_updated_at, created_at, updated_at
            FROM chat_memories
            WHERE user_id = :user_id AND content = :content AND deleted_at IS NULL
            LIMIT 1");
        $stmt->execute([':user_id' => $userId, ':content' => $content]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function update(int $id, int $userId, array $fields): ?array {
        $sets = [];
        $params = [':id' => $id, ':user_id' => $userId, ':updated_at' => app_now()];
        $current = null;
        $nextContent = null;
        $nextCategory = null;
        $nextMemoryType = null;
        $nextSubjectKey = null;
        if ((array_key_exists('content', $fields) || array_key_exists('category', $fields)) && !array_key_exists('memory_type', $fields)) {
            $current = $this->findForUser($id, $userId);
            if ($current === null) {
                return null;
            }
            $nextContent = (string)($current['content'] ?? '');
            $nextCategory = (string)($current['category'] ?? '');
            $nextMemoryType = (string)($current['memory_type'] ?? '');
            $nextSubjectKey = (string)($current['subject_key'] ?? '');
        }
        if (array_key_exists('content', $fields)) {
            $content = $this->normalizeContent((string)$fields['content']);
            $sets[] = 'content = :content';
            $sets[] = 'tokens = :tokens';
            $sets[] = 'embedding = NULL';
            $sets[] = "embedding_model = ''";
            $sets[] = 'embedding_dim = 0';
            $sets[] = 'embedding_updated_at = NULL';
            $params[':content'] = $content;
            $params[':tokens'] = $this->estimateTokens($content);
            $nextContent = $content;
        }
        if (array_key_exists('enabled', $fields)) {
            $sets[] = 'enabled = :enabled';
            $params[':enabled'] = !empty($fields['enabled']) ? 1 : 0;
        }
        if (array_key_exists('governance_status', $fields)) {
            $status = self::normalizeGovernanceStatus((string)$fields['governance_status']);
            $sets[] = 'governance_status = :governance_status';
            $params[':governance_status'] = $status;
            if ($status === 'classified') {
                $sets[] = 'superseded_by_id = 0';
                $sets[] = 'superseded_at = NULL';
            }
        }
        if (array_key_exists('governance_reason', $fields)) {
            $sets[] = 'governance_reason = :governance_reason';
            $params[':governance_reason'] = self::normalizeGovernanceText((string)$fields['governance_reason'], 600);
        }
        if (array_key_exists('governance_evidence', $fields)) {
            $sets[] = 'governance_evidence = :governance_evidence';
            $params[':governance_evidence'] = self::normalizeGovernanceText((string)$fields['governance_evidence'], 800);
        }
        if (array_key_exists('governance_model', $fields)) {
            $sets[] = 'governance_model = :governance_model';
            $params[':governance_model'] = self::normalizeGovernanceText((string)$fields['governance_model'], 120);
        }
        if (array_key_exists('governance_reason', $fields) || array_key_exists('governance_evidence', $fields) || array_key_exists('governance_model', $fields)) {
            $sets[] = 'governance_updated_at = :governance_updated_at';
            $params[':governance_updated_at'] = app_now();
        }
        if (array_key_exists('category', $fields)) {
            $category = $this->normalizeCategory((string)$fields['category']);
            $sets[] = 'category = :category';
            $params[':category'] = $category;
            $nextCategory = $category;
        }
        if (array_key_exists('memory_type', $fields)) {
            $sets[] = 'memory_type = :memory_type';
            $memoryType = $this->normalizeMemoryType((string)$fields['memory_type']);
            $params[':memory_type'] = $memoryType;
            $nextMemoryType = $memoryType;
        }
        if (!array_key_exists('memory_type', $fields) && ($nextContent !== null || $nextCategory !== null)) {
            $memoryType = ChatContextFormatter::inferMemoryType((string)$nextContent, (string)$nextCategory);
            $sets[] = 'memory_type = :inferred_memory_type';
            $params[':inferred_memory_type'] = $memoryType;
            $nextMemoryType = $memoryType;
        }
        if (array_key_exists('subject_key', $fields)) {
            $subjectKey = ChatMemoryGovernance::normalizeSubjectKey((string)$fields['subject_key']);
            $sets[] = 'subject_key = :subject_key';
            $params[':subject_key'] = $subjectKey;
            $nextSubjectKey = $subjectKey;
        }
        if (array_key_exists('confidence', $fields)) {
            $sets[] = 'confidence = :confidence';
            $params[':confidence'] = max(0.0, min(1.0, (float)$fields['confidence']));
        }
        if (array_key_exists('stale_policy', $fields)) {
            $sets[] = 'stale_policy = :stale_policy';
            $params[':stale_policy'] = ChatMemoryGovernance::normalizeStalePolicy((string)$fields['stale_policy']);
        }
        if (array_key_exists('observed_at', $fields)) {
            $sets[] = 'observed_at = :observed_at';
            $params[':observed_at'] = trim((string)$fields['observed_at']) !== ''
                ? ChatContextTime::normalizeTimestamp((string)$fields['observed_at'])
                : null;
        }
        if (array_key_exists('weight', $fields)) {
            $sets[] = 'weight = :weight';
            $params[':weight'] = max(0, min(10, (int)$fields['weight']));
        }
        if ($nextContent !== null || $nextCategory !== null || $nextMemoryType !== null || $nextSubjectKey !== null || array_key_exists('expires_at', $fields)) {
            if ($current === null) {
                $current = $this->findForUser($id, $userId);
                if ($current === null) {
                    return null;
                }
            }
            $contentForGovernance = $nextContent !== null ? $nextContent : (string)($current['content'] ?? '');
            $categoryForGovernance = $nextCategory !== null ? $nextCategory : (string)($current['category'] ?? '');
            $typeForGovernance = $nextMemoryType !== null ? $nextMemoryType : (string)($current['memory_type'] ?? '');
            $subjectForGovernance = $nextSubjectKey !== null ? $nextSubjectKey : (string)($current['subject_key'] ?? '');
            if ($subjectForGovernance === '') {
                $subjectForGovernance = ChatMemoryGovernance::inferSubjectKey($contentForGovernance, $categoryForGovernance, $typeForGovernance);
                $sets[] = 'subject_key = :inferred_subject_key';
                $params[':inferred_subject_key'] = $subjectForGovernance;
            }
            if (ChatMemoryGovernance::shouldTreatAsTemporary($contentForGovernance, $categoryForGovernance, $typeForGovernance, $subjectForGovernance)) {
                $typeForGovernance = 'temporary_state';
                $sets[] = 'memory_type = :governed_memory_type';
                $params[':governed_memory_type'] = $typeForGovernance;
            }
            $expiry = ChatMemoryGovernance::resolveExpiry(
                $typeForGovernance,
                $subjectForGovernance,
                $contentForGovernance,
                $categoryForGovernance,
                array_key_exists('expires_at', $fields) ? $fields['expires_at'] : null,
                array_key_exists('observed_at', $fields) ? (string)$fields['observed_at'] : (string)($current['observed_at'] ?? '')
            );
            $sets[] = 'expires_at = :governed_expires_at';
            $params[':governed_expires_at'] = $expiry['expires_at'];
            if (!array_key_exists('stale_policy', $fields)) {
                $sets[] = 'stale_policy = :governed_stale_policy';
                $params[':governed_stale_policy'] = (string)$expiry['stale_policy'];
            }
        }
        if (empty($sets)) {
            return $this->findForUser($id, $userId);
        }
        $sets = $this->dedupeSetClauses($sets);
        $sets[] = 'updated_at = :updated_at';
        $sql = 'UPDATE chat_memories SET ' . implode(', ', $sets) . ' WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($this->paramsForSql($params, $sql));
        $updated = $this->findForUser($id, $userId);
        if ($updated !== null
            && self::normalizeGovernanceStatus((string)($updated['governance_status'] ?? 'classified')) !== 'provisional'
            && !empty($updated['subject_key'])
            && ChatMemoryGovernance::shouldSupersedeSubject((string)$updated['subject_key'])) {
            $this->supersedeOlderSubjectMemories($userId, (string)$updated['subject_key'], $id);
            $updated = $this->findForUser($id, $userId) ?: $updated;
        }
        return $updated;
    }

    public function softDelete(int $id, int $userId): bool {
        $stmt = $this->pdo->prepare("UPDATE chat_memories SET deleted_at = :deleted_at, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $now = app_now();
        $stmt->execute([':deleted_at' => $now, ':updated_at' => $now, ':id' => $id, ':user_id' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function findForUser(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT id, user_id, content, source, category, memory_type, subject_key, stale_policy, observed_at, confidence, expires_at, superseded_by_id, superseded_at, weight, origin, tokens, enabled, governance_status, governance_reason, governance_evidence, governance_model, governance_updated_at, created_at, updated_at
            FROM chat_memories
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL
            LIMIT 1");
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function normalizeContent(string $content): string {
        $content = trim($content);
        $length = function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);
        if ($content === '' || $length > 4000) {
            throw new InvalidArgumentException('记忆内容不能为空且不能超过 4000 字');
        }
        return $content;
    }

    private function normalizeCategory(string $category): string {
        $category = trim($category);
        if ($category === '') {
            return '';
        }
        // 允许中英文 + 数字 + 几个常用符号，限长 32 字
        $length = function_exists('mb_strlen') ? mb_strlen($category, 'UTF-8') : strlen($category);
        if ($length > 32) {
            $category = function_exists('mb_substr') ? mb_substr($category, 0, 32, 'UTF-8') : substr($category, 0, 32);
        }
        return $category;
    }

    private function normalizeMemoryType(string $type): string {
        return ChatContextFormatter::normalizeMemoryType($type);
    }

    public static function normalizeGovernanceStatus(string $status): string {
        $status = strtolower(trim($status));
        return in_array($status, ['provisional', 'classified'], true) ? $status : 'classified';
    }

    public static function isProvisional(array $memory): bool {
        return self::normalizeGovernanceStatus((string)($memory['governance_status'] ?? 'classified')) === 'provisional';
    }

    public static function normalizeGovernanceText(string $text, int $maxLength): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return '';
        }
        $maxLength = max(20, $maxLength);
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length <= $maxLength) {
            return $text;
        }
        return function_exists('mb_substr') ? mb_substr($text, 0, $maxLength, 'UTF-8') : substr($text, 0, $maxLength);
    }

    private function normalizeNullableTimestamp($value): ?string {
        $timestamp = trim((string)$value);
        if ($timestamp === '') {
            return null;
        }
        return ChatContextTime::normalizeTimestamp($timestamp);
    }

    private function estimateTokens(string $content): int {
        // 粗估：中文 1 字 ≈ 1 token，英文 4 字符 ≈ 1 token。
        // 简单用 mb_strlen 作上限，后续可替换为精准计算。
        $len = function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);
        return max(1, (int)ceil($len / 2));
    }

    // ========================================================================
    // Embedding（向量检索）相关方法
    // ========================================================================

    /**
     * 给一条记忆写入 embedding（覆盖已有值）。
     * 仅在 row 属于 userId 且未被删除时生效。
     */
    public function saveEmbedding(int $id, int $userId, string $bytes, string $model, int $dim): bool {
        $stmt = $this->pdo->prepare("UPDATE chat_memories SET embedding = :bytes, embedding_model = :model, embedding_dim = :dim, embedding_updated_at = :updated_at
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $stmt->bindValue(':bytes', $bytes, PDO::PARAM_LOB);
        $stmt->bindValue(':model', $model);
        $stmt->bindValue(':dim', $dim, PDO::PARAM_INT);
        $stmt->bindValue(':updated_at', app_now());
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    /**
     * 列出「需要补写或重算 embedding」的条目。
     * 条件：enabled=1 + 未删除 + (embedding IS NULL OR embedding_model != currentModel)
     * 用于批量重算 / 异步补齐。
     */
    public function listMissingEmbedding(int $userId, string $currentModel, int $limit = 100): array {
        $limit = max(1, min($limit, 500));
        $eligibleSql = ChatMemoryGovernance::contextEligibilitySql(':now', ':min_confidence');
        $sql = "SELECT id, content FROM chat_memories
                WHERE user_id = :user_id AND deleted_at IS NULL
                  AND ({$eligibleSql})
                  AND (embedding IS NULL OR embedding_model != :model OR embedding_model = '')
                ORDER BY CASE WHEN governance_status = 'provisional' THEN 1 ELSE 0 END DESC, weight DESC, updated_at DESC, id DESC
                LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':user_id' => $userId,
            ':model' => $currentModel,
            ':min_confidence' => ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE,
            ':now' => app_now(),
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * 计数「待向量化」的条目（用于前端「批量重算」按钮上的角标）。
     */
    public function countMissingEmbedding(int $userId, string $currentModel): int {
        $eligibleSql = ChatMemoryGovernance::contextEligibilitySql(':now', ':min_confidence');
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM chat_memories
            WHERE user_id = :user_id AND deleted_at IS NULL
              AND ({$eligibleSql})
              AND (embedding IS NULL OR embedding_model != :model OR embedding_model = '')");
        $stmt->execute([
            ':user_id' => $userId,
            ':model' => $currentModel,
            ':min_confidence' => ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE,
            ':now' => app_now(),
        ]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * 拉「可用作向量检索的候选」记忆 + embedding bytes。
     * 仅取与当前 model 一致的记忆；其它（pending / stale）按需走 fallback 排序，不参与向量检索。
     *
     * @return array<int, array{id:int, content:string, category:string, weight:int, embedding:string, embedding_dim:int}>
     */
    public function listForEmbeddingRetrieval(int $userId, string $currentModel, int $limit = 200, string $baseTime = ''): array {
        $limit = max(1, min($limit, 500));
        $now = ChatContextTime::normalizeTimestamp($baseTime);
        if ($now === '') {
            $now = app_now();
        }
        $eligibleSql = ChatMemoryGovernance::contextEligibilitySql(':now', ':min_confidence');
        $sql = "SELECT id, content, category, memory_type, subject_key, stale_policy, observed_at, confidence, expires_at, superseded_by_id, superseded_at, weight, governance_status, embedding, embedding_dim, created_at, updated_at
                FROM chat_memories
                WHERE user_id = :user_id AND deleted_at IS NULL
                  AND confidence >= :min_confidence
                  AND embedding IS NOT NULL AND embedding_model = :model
                  AND ({$eligibleSql})
                ORDER BY CASE WHEN governance_status = 'provisional' THEN 1 ELSE 0 END DESC, weight DESC, updated_at DESC, id DESC
                LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':user_id' => $userId, ':model' => $currentModel, ':min_confidence' => ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE, ':now' => $now]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function supersedeOlderSubjectMemories(int $userId, string $subjectKey, int $newId): void {
        $subjectKey = ChatMemoryGovernance::normalizeSubjectKey($subjectKey);
        if ($subjectKey === '' || $newId <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare("UPDATE chat_memories
            SET superseded_by_id = :new_id, superseded_at = :superseded_at, updated_at = :updated_at
            WHERE user_id = :user_id
              AND id <> :new_id
              AND subject_key = :subject_key
              AND deleted_at IS NULL
              AND superseded_by_id = 0
              AND governance_status <> 'provisional'");
        $now = app_now();
        $stmt->execute([
            ':new_id' => $newId,
            ':superseded_at' => $now,
            ':updated_at' => $now,
            ':user_id' => $userId,
            ':subject_key' => $subjectKey,
        ]);
    }

    private function dedupeSetClauses(array $sets): array {
        $ordered = [];
        foreach ($sets as $clause) {
            $clause = trim((string)$clause);
            if ($clause === '') {
                continue;
            }
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=/', $clause, $m)) {
                $ordered[$m[1]] = $clause;
            } else {
                $ordered[] = $clause;
            }
        }
        return array_values($ordered);
    }

    private function paramsForSql(array $params, string $sql): array {
        preg_match_all('/:[A-Za-z_][A-Za-z0-9_]*/', $sql, $matches);
        $allowed = array_fill_keys($matches[0] ?? [], true);
        return array_intersect_key($params, $allowed);
    }

    private function ensureGovernanceSchema(): void {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;

        $columns = [];
        try {
            $stmt = $this->pdo->query('PRAGMA table_info(chat_memories)');
            foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
                $columns[(string)$row['name']] = true;
            }
        } catch (Throwable $e) {
            AppLogger::warning('CHAT_MEMORY_SCHEMA_CHECK_FAILED', ['message' => $e->getMessage()]);
            return;
        }

        if (empty($columns)) {
            return;
        }

        $required = [
            'category' => "ALTER TABLE chat_memories ADD COLUMN category TEXT NOT NULL DEFAULT ''",
            'weight' => "ALTER TABLE chat_memories ADD COLUMN weight INTEGER NOT NULL DEFAULT 0",
            'origin' => "ALTER TABLE chat_memories ADD COLUMN origin TEXT NOT NULL DEFAULT ''",
            'tokens' => "ALTER TABLE chat_memories ADD COLUMN tokens INTEGER NOT NULL DEFAULT 0",
            'memory_type' => "ALTER TABLE chat_memories ADD COLUMN memory_type TEXT NOT NULL DEFAULT 'other'",
            'confidence' => "ALTER TABLE chat_memories ADD COLUMN confidence REAL NOT NULL DEFAULT 0.7",
            'expires_at' => "ALTER TABLE chat_memories ADD COLUMN expires_at TEXT DEFAULT NULL",
            'subject_key' => "ALTER TABLE chat_memories ADD COLUMN subject_key TEXT NOT NULL DEFAULT ''",
            'stale_policy' => "ALTER TABLE chat_memories ADD COLUMN stale_policy TEXT NOT NULL DEFAULT ''",
            'observed_at' => "ALTER TABLE chat_memories ADD COLUMN observed_at TEXT DEFAULT NULL",
            'superseded_by_id' => "ALTER TABLE chat_memories ADD COLUMN superseded_by_id INTEGER NOT NULL DEFAULT 0",
            'superseded_at' => "ALTER TABLE chat_memories ADD COLUMN superseded_at TEXT DEFAULT NULL",
            'governance_status' => "ALTER TABLE chat_memories ADD COLUMN governance_status TEXT NOT NULL DEFAULT 'classified'",
            'governance_reason' => "ALTER TABLE chat_memories ADD COLUMN governance_reason TEXT NOT NULL DEFAULT ''",
            'governance_evidence' => "ALTER TABLE chat_memories ADD COLUMN governance_evidence TEXT NOT NULL DEFAULT ''",
            'governance_model' => "ALTER TABLE chat_memories ADD COLUMN governance_model TEXT NOT NULL DEFAULT ''",
            'governance_updated_at' => "ALTER TABLE chat_memories ADD COLUMN governance_updated_at TEXT DEFAULT NULL",
            'embedding' => "ALTER TABLE chat_memories ADD COLUMN embedding BLOB DEFAULT NULL",
            'embedding_model' => "ALTER TABLE chat_memories ADD COLUMN embedding_model TEXT NOT NULL DEFAULT ''",
            'embedding_dim' => "ALTER TABLE chat_memories ADD COLUMN embedding_dim INTEGER NOT NULL DEFAULT 0",
            'embedding_updated_at' => "ALTER TABLE chat_memories ADD COLUMN embedding_updated_at TEXT DEFAULT NULL",
        ];

        $added = [];
        foreach ($required as $column => $sql) {
            if (isset($columns[$column])) {
                continue;
            }
            try {
                $this->pdo->exec($sql);
                $columns[$column] = true;
                $added[] = $column;
            } catch (Throwable $e) {
                AppLogger::warning('CHAT_MEMORY_SCHEMA_COLUMN_FAILED', ['column' => $column, 'message' => $e->getMessage()]);
            }
        }

        try {
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_subject ON chat_memories(user_id, enabled, deleted_at, subject_key, superseded_by_id, updated_at)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_governed_context ON chat_memories(user_id, enabled, deleted_at, superseded_by_id, confidence, expires_at, updated_at)');
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_governance ON chat_memories(user_id, enabled, deleted_at, governance_status, updated_at)');
        } catch (Throwable $e) {
            AppLogger::warning('CHAT_MEMORY_SCHEMA_INDEX_FAILED', ['message' => $e->getMessage()]);
        }

        if (!empty($added)) {
            AppLogger::warning('CHAT_MEMORY_SCHEMA_AUTO_PATCHED', ['columns' => $added]);
        }
    }
}
