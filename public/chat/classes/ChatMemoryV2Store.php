<?php

class ChatMemoryV2Store {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function countGroupedByUser(int $userId): array {
        $stmt = $this->pdo->prepare("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active,
            SUM(CASE WHEN source IN ('manual','imported') THEN 1 ELSE 0 END) AS manual,
            SUM(CASE WHEN source NOT IN ('manual','imported') THEN 1 ELSE 0 END) AS auto,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status = 'archived' THEN 1 ELSE 0 END) AS archived
            FROM memory_items
            WHERE user_id = :user_id AND status <> 'deleted' AND deleted_at IS NULL");
        $stmt->execute([':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'total' => (int)($row['total'] ?? 0),
            'active' => (int)($row['active'] ?? 0),
            'manual' => (int)($row['manual'] ?? 0),
            'auto' => (int)($row['auto'] ?? 0),
            'pending' => (int)($row['pending'] ?? 0),
            'archived' => (int)($row['archived'] ?? 0),
        ];
    }

    public function countGroupedAll(): array {
        $row = $this->pdo->query("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active,
            SUM(CASE WHEN source IN ('manual','imported') THEN 1 ELSE 0 END) AS manual,
            SUM(CASE WHEN source NOT IN ('manual','imported') THEN 1 ELSE 0 END) AS auto,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN status = 'archived' THEN 1 ELSE 0 END) AS archived
            FROM memory_items
            WHERE status <> 'deleted' AND deleted_at IS NULL")->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'total' => (int)($row['total'] ?? 0),
            'active' => (int)($row['active'] ?? 0),
            'manual' => (int)($row['manual'] ?? 0),
            'auto' => (int)($row['auto'] ?? 0),
            'pending' => (int)($row['pending'] ?? 0),
            'archived' => (int)($row['archived'] ?? 0),
        ];
    }

    public function listByUser(int $userId, int $limit = 200, string $embeddingModel = '', int $offset = 0): array {
        $limit = max(1, min(10000, $limit));
        $offset = max(0, $offset);
        $embeddingJoinCondition = $embeddingModel !== ''
            ? 'e.memory_id = m.id AND e.embedding_model = :embedding_model'
            : 'e.memory_id = m.id AND e.id = (SELECT MIN(e2.id) FROM memory_embeddings e2 WHERE e2.memory_id = m.id)';
        $stmt = $this->pdo->prepare("SELECT
                m.*,
                e.embedding_model,
                e.embedding_dim,
                e.updated_at AS embedding_updated_at,
                CASE WHEN e.id IS NULL THEN 0 ELSE 1 END AS has_embedding
            FROM memory_items m
            LEFT JOIN memory_embeddings e ON {$embeddingJoinCondition}
            WHERE m.user_id = :user_id AND m.status <> 'deleted' AND m.deleted_at IS NULL
            ORDER BY
                CASE m.status WHEN 'active' THEN 0 WHEN 'pending' THEN 1 WHEN 'archived' THEN 2 ELSE 3 END,
                m.importance DESC,
                m.updated_at DESC,
                m.id DESC
            LIMIT {$limit} OFFSET {$offset}");
        $params = [':user_id' => $userId];
        if ($embeddingModel !== '') {
            $params[':embedding_model'] = $embeddingModel;
        }
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(function (array $row) use ($embeddingModel): array {
            return $this->hydrateForLegacyUi($row, $embeddingModel);
        }, $rows);
    }

    public function listForCleanup(int $userId, string $embeddingModel = '', int $limit = 5000, array $statuses = ['active']): array {
        $limit = max(1, min(10000, $limit));
        $statuses = array_values(array_intersect(
            array_map(static fn($status): string => strtolower(trim((string)$status)), $statuses),
            ['active', 'pending', 'archived']
        ));
        if (empty($statuses)) {
            $statuses = ['active'];
        }
        $statusParams = [];
        $statusPlaceholders = [];
        foreach ($statuses as $index => $status) {
            $key = ':status_' . $index;
            $statusPlaceholders[] = $key;
            $statusParams[$key] = $status;
        }
        $embeddingJoinCondition = $embeddingModel !== ''
            ? 'e.memory_id = m.id AND e.embedding_model = :embedding_model'
            : 'e.memory_id = m.id AND e.id = (SELECT MIN(e2.id) FROM memory_embeddings e2 WHERE e2.memory_id = m.id)';
        $stmt = $this->pdo->prepare("SELECT
                m.id, m.user_id, m.content, m.status, m.kind, m.source, m.confidence, m.importance, m.created_at, m.updated_at,
                e.embedding, e.embedding_model, e.embedding_dim, e.content_hash
            FROM memory_items m
            LEFT JOIN memory_embeddings e ON {$embeddingJoinCondition}
            WHERE m.user_id = :user_id
              AND m.status IN (" . implode(',', $statusPlaceholders) . ")
              AND m.deleted_at IS NULL
            ORDER BY m.status ASC, m.importance DESC, m.updated_at DESC, m.id DESC
            LIMIT {$limit}");
        $params = array_merge([':user_id' => $userId], $statusParams);
        if ($embeddingModel !== '') {
            $params[':embedding_model'] = $embeddingModel;
        }
        $stmt->execute($params);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function listForContext(int $userId, int $limit = 20): array {
        $limit = max(1, min(50, $limit));
        $stmt = $this->pdo->prepare("SELECT id, user_id, content, status, kind, source, confidence, importance, legacy_memory_id, created_by, metadata, created_at, updated_at
            FROM memory_items
            WHERE user_id = :user_id AND status = 'active' AND deleted_at IS NULL
            ORDER BY importance DESC, updated_at DESC, id DESC
            LIMIT {$limit}");
        $stmt->execute([':user_id' => $userId]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function listForEmbeddingRetrieval(int $userId, string $model, int $limit = 200): array {
        $limit = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare("SELECT
                m.id, m.user_id, m.content, m.status, m.kind, m.source, m.confidence, m.importance, m.created_at, m.updated_at,
                e.embedding, e.embedding_dim, e.embedding_model
            FROM memory_items m
            INNER JOIN memory_embeddings e ON e.memory_id = m.id
            WHERE m.user_id = :user_id
              AND m.status = 'active'
              AND m.deleted_at IS NULL
              AND e.embedding_model = :model
            ORDER BY m.importance DESC, m.updated_at DESC, m.id DESC
            LIMIT {$limit}");
        $stmt->execute([':user_id' => $userId, ':model' => $model]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function listMissingEmbedding(int $userId, string $model, int $limit = 100): array {
        $limit = max(1, min(500, $limit));
        $scanLimit = max($limit * 10, 5000);
        $stmt = $this->pdo->prepare("SELECT m.id, m.content, e.content_hash
            FROM memory_items m
            LEFT JOIN memory_embeddings e ON e.memory_id = m.id AND e.embedding_model = :model
            WHERE m.user_id = :user_id
              AND m.status = 'active'
              AND m.deleted_at IS NULL
            ORDER BY CASE m.status WHEN 'active' THEN 0 ELSE 1 END, m.importance DESC, m.updated_at DESC, m.id DESC
            LIMIT {$scanLimit}");
        $stmt->execute([
            ':user_id' => $userId,
            ':model' => $model,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $missing = [];
        foreach ($rows as $row) {
            if ((string)($row['content_hash'] ?? '') !== self::contentHash((string)$row['content'])) {
                $missing[] = ['id' => (int)$row['id'], 'content' => (string)$row['content']];
                if (count($missing) >= $limit) {
                    break;
                }
            }
        }
        return $missing;
    }

    public function countMissingEmbedding(int $userId, string $model): int {
        $stmt = $this->pdo->prepare("SELECT m.id, m.content, e.content_hash
            FROM memory_items m
            LEFT JOIN memory_embeddings e ON e.memory_id = m.id AND e.embedding_model = :model
            WHERE m.user_id = :user_id
              AND m.status = 'active'
              AND m.deleted_at IS NULL");
        $stmt->execute([':user_id' => $userId, ':model' => $model]);
        $count = 0;
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            if ((string)($row['content_hash'] ?? '') !== self::contentHash((string)$row['content'])) {
                $count++;
            }
        }
        return $count;
    }

    public function findForUser(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT * FROM memory_items WHERE id = :id AND user_id = :user_id AND status <> 'deleted' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function findByLegacyId(int $userId, int $legacyMemoryId): ?array {
        if ($legacyMemoryId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT * FROM memory_items WHERE user_id = :user_id AND legacy_memory_id = :legacy_memory_id LIMIT 1");
        $stmt->execute([':user_id' => $userId, ':legacy_memory_id' => $legacyMemoryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function findByNormalizedContent(int $userId, string $content): ?array {
        $normalized = $this->normalizeContentLoose($content);
        if ($normalized === '') {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT * FROM memory_items WHERE user_id = :user_id AND status <> 'deleted' AND deleted_at IS NULL");
        $stmt->execute([':user_id' => $userId]);
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            if ($this->normalizeContentLoose((string)($row['content'] ?? '')) === $normalized) {
                return $this->hydrate($row);
            }
        }
        return null;
    }

    public function create(int $userId, string $content, array $fields = []): array {
        $content = $this->normalizeContent($content);
        $status = self::normalizeStatus((string)($fields['status'] ?? 'active'));
        $kind = self::normalizeKind((string)($fields['kind'] ?? 'other'));
        $source = trim((string)($fields['source'] ?? 'manual'));
        if ($source === '') {
            $source = 'manual';
        }
        $importance = max(0, min(10, (int)($fields['importance'] ?? ($fields['weight'] ?? 0))));
        $confidence = max(0.0, min(1.0, (float)($fields['confidence'] ?? 0.8)));
        $legacyMemoryId = max(0, (int)($fields['legacy_memory_id'] ?? 0));
        $createdBy = trim((string)($fields['created_by'] ?? 'user'));
        if ($createdBy === '') {
            $createdBy = 'user';
        }
        $metadata = is_array($fields['metadata'] ?? null) ? $fields['metadata'] : [];
        $now = app_now();
        $createdAt = trim((string)($fields['created_at'] ?? '')) ?: $now;
        $updatedAt = trim((string)($fields['updated_at'] ?? '')) ?: $now;
        $archivedAt = $status === 'archived' ? (trim((string)($fields['archived_at'] ?? '')) ?: $updatedAt) : null;

        $stmt = $this->pdo->prepare("INSERT INTO memory_items
            (user_id, content, status, kind, source, confidence, importance, legacy_memory_id, created_by, archived_at, deleted_at, metadata, created_at, updated_at)
            VALUES (:user_id, :content, :status, :kind, :source, :confidence, :importance, :legacy_memory_id, :created_by, :archived_at, NULL, :metadata, :created_at, :updated_at)");
        $stmt->execute([
            ':user_id' => $userId,
            ':content' => $content,
            ':status' => $status,
            ':kind' => $kind,
            ':source' => $source,
            ':confidence' => $confidence,
            ':importance' => $importance,
            ':legacy_memory_id' => $legacyMemoryId,
            ':created_by' => $createdBy,
            ':archived_at' => $archivedAt,
            ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ':created_at' => $createdAt,
            ':updated_at' => $updatedAt,
        ]);
        return $this->findForUser((int)$this->pdo->lastInsertId(), $userId) ?: [];
    }

    public function createManual(int $userId, string $content, array $fields = []): array {
        $existing = $this->findByNormalizedContent($userId, $content);
        if ($existing !== null && (string)($existing['status'] ?? '') !== 'archived') {
            return $existing;
        }
        $fields['status'] = $fields['status'] ?? 'active';
        $fields['source'] = $fields['source'] ?? 'manual';
        $fields['created_by'] = $fields['created_by'] ?? 'user';
        return $this->create($userId, $content, $fields);
    }

    public function update(int $id, int $userId, array $fields): ?array {
        $current = $this->findForUser($id, $userId);
        if ($current === null) {
            return null;
        }
        $sets = [];
        $params = [':id' => $id, ':user_id' => $userId, ':updated_at' => app_now()];
        if (array_key_exists('content', $fields)) {
            $sets[] = 'content = :content';
            $params[':content'] = $this->normalizeContent((string)$fields['content']);
            $this->deleteEmbeddingsForMemory($id);
        }
        if (array_key_exists('enabled', $fields)) {
            $fields['status'] = !empty($fields['enabled']) ? 'active' : 'archived';
        }
        if (array_key_exists('status', $fields)) {
            $status = self::normalizeStatus((string)$fields['status']);
            $sets[] = 'status = :status';
            $params[':status'] = $status;
            $sets[] = 'archived_at = :archived_at';
            $params[':archived_at'] = $status === 'archived' ? app_now() : null;
        }
        if (array_key_exists('importance', $fields) || array_key_exists('weight', $fields)) {
            $sets[] = 'importance = :importance';
            $params[':importance'] = max(0, min(10, (int)($fields['importance'] ?? $fields['weight'])));
        }
        if (array_key_exists('kind', $fields) || array_key_exists('memory_type', $fields)) {
            $sets[] = 'kind = :kind';
            $params[':kind'] = self::normalizeKind((string)($fields['kind'] ?? $fields['memory_type']));
        }
        if (array_key_exists('confidence', $fields)) {
            $sets[] = 'confidence = :confidence';
            $params[':confidence'] = max(0.0, min(1.0, (float)$fields['confidence']));
        }
        if (empty($sets)) {
            return $current;
        }
        $sets[] = 'updated_at = :updated_at';
        $stmt = $this->pdo->prepare('UPDATE memory_items SET ' . implode(', ', $sets) . ' WHERE id = :id AND user_id = :user_id AND status <> \'deleted\' AND deleted_at IS NULL');
        $stmt->execute($params);
        return $this->findForUser($id, $userId);
    }

    public function softDelete(int $id, int $userId): bool {
        $now = app_now();
        $stmt = $this->pdo->prepare("UPDATE memory_items
            SET status = 'deleted', deleted_at = :deleted_at, updated_at = :updated_at
            WHERE id = :id AND user_id = :user_id AND status <> 'deleted' AND deleted_at IS NULL");
        $stmt->execute([':deleted_at' => $now, ':updated_at' => $now, ':id' => $id, ':user_id' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function hardDelete(int $id, int $userId): bool {
        if ($id <= 0 || $userId <= 0) {
            return false;
        }
        $this->deleteEmbeddingsForMemory($id);
        $stmt = $this->pdo->prepare('DELETE FROM memory_items WHERE id = :id AND user_id = :user_id');
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function saveEmbedding(int $memoryId, int $userId, string $bytes, string $model, int $dim, string $content = ''): bool {
        $memory = $this->findForUser($memoryId, $userId);
        if ($memory === null) {
            return false;
        }
        $hash = self::contentHash($content !== '' ? $content : (string)$memory['content']);
        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT INTO memory_embeddings
            (memory_id, user_id, embedding, embedding_model, embedding_dim, content_hash, created_at, updated_at)
            VALUES (:memory_id, :user_id, :embedding, :embedding_model, :embedding_dim, :content_hash, :created_at, :updated_at)
            ON CONFLICT(memory_id, embedding_model) DO UPDATE SET
                embedding = :embedding2,
                embedding_dim = :embedding_dim2,
                content_hash = :content_hash2,
                updated_at = :updated_at2");
        $stmt->bindValue(':memory_id', $memoryId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':embedding', $bytes, PDO::PARAM_LOB);
        $stmt->bindValue(':embedding_model', $model);
        $stmt->bindValue(':embedding_dim', $dim, PDO::PARAM_INT);
        $stmt->bindValue(':content_hash', $hash);
        $stmt->bindValue(':created_at', $now);
        $stmt->bindValue(':updated_at', $now);
        $stmt->bindValue(':embedding2', $bytes, PDO::PARAM_LOB);
        $stmt->bindValue(':embedding_dim2', $dim, PDO::PARAM_INT);
        $stmt->bindValue(':content_hash2', $hash);
        $stmt->bindValue(':updated_at2', $now);
        $stmt->execute();
        return true;
    }

    public function hydrateForLegacyUi(array $row, string $embeddingModel = ''): array {
        $row = $this->hydrate($row);
        $hasEmbedding = !empty($row['has_embedding']);
        $rowModel = (string)($row['embedding_model'] ?? '');
        $status = (string)($row['status'] ?? 'active');
        $row['enabled'] = $status === 'active' ? 1 : 0;
        $row['weight'] = (int)($row['importance'] ?? 0);
        $row['origin'] = (string)($row['source'] ?? '');
        $row['source'] = (string)($row['source'] ?? '');
        $row['category'] = (string)($row['kind'] ?? 'other');
        $row['memory_type'] = (string)($row['kind'] ?? 'other');
        $row['governance_status'] = $status === 'pending' ? 'provisional' : 'classified';
        if ($embeddingModel === '') {
            $row['embedding_status'] = $hasEmbedding ? 'ready' : 'disabled';
        } elseif (!$hasEmbedding) {
            $row['embedding_status'] = in_array($status, ['active', 'pending'], true) ? 'pending' : 'disabled';
        } elseif ($rowModel === $embeddingModel) {
            $row['embedding_status'] = 'ready';
        } else {
            $row['embedding_status'] = 'stale';
        }
        return $row;
    }

    public function hydrate(array $row): array {
        foreach (['id', 'user_id', 'importance', 'legacy_memory_id', 'embedding_dim', 'has_embedding'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int)$row[$key];
            }
        }
        foreach (['confidence'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (float)$row[$key];
            }
        }
        if (isset($row['metadata']) && is_string($row['metadata'])) {
            $decoded = json_decode($row['metadata'], true);
            $row['metadata'] = is_array($decoded) ? $decoded : [];
        }
        return $row;
    }

    public static function normalizeStatus(string $status): string {
        $status = strtolower(trim($status));
        if ($status === 'pending') {
            return 'archived';
        }
        return in_array($status, ['active', 'archived', 'deleted'], true) ? $status : 'active';
    }

    public static function normalizeKind(string $kind): string {
        $kind = strtolower(trim($kind));
        $map = [
            'stable_fact' => 'fact',
            'temporary_state' => 'other',
            'preference' => 'preference',
            'project' => 'project',
            'instruction' => 'instruction',
            'fact' => 'fact',
            'other' => 'other',
        ];
        return $map[$kind] ?? 'other';
    }

    public static function contentHash(string $content): string {
        return hash('sha256', trim(preg_replace('/\s+/u', ' ', $content) ?? $content));
    }

    private function deleteEmbeddingsForMemory(int $memoryId): void {
        $stmt = $this->pdo->prepare('DELETE FROM memory_embeddings WHERE memory_id = :memory_id');
        $stmt->execute([':memory_id' => $memoryId]);
    }

    private function normalizeContent(string $content): string {
        $content = trim($content);
        $length = function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);
        if ($content === '' || $length > 4000) {
            throw new InvalidArgumentException('Memory content cannot be empty or longer than 4000 characters.');
        }
        return $content;
    }

    private function normalizeContentLoose(string $content): string {
        $content = trim(preg_replace('/\s+/u', ' ', $content) ?? $content);
        return function_exists('mb_strtolower') ? mb_strtolower($content, 'UTF-8') : strtolower($content);
    }
}
