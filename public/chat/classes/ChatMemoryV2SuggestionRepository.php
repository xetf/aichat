<?php

class ChatMemoryV2SuggestionRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function create(int $userId, string $action, string $content, array $fields = []): array {
        $action = self::normalizeAction($action);
        $content = trim($content);
        $targetMemoryId = max(0, (int)($fields['target_memory_id'] ?? 0));
        $related = is_array($fields['related_memory_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $fields['related_memory_ids']), static fn(int $id): bool => $id > 0))
            : [];
        $confidence = max(0.0, min(1.0, (float)($fields['confidence'] ?? 0.0)));
        $reason = trim((string)($fields['reason'] ?? ''));
        $payload = is_array($fields['payload'] ?? null) ? $fields['payload'] : [];
        $source = trim((string)($fields['source'] ?? 'agent'));
        if ($source === '') {
            $source = 'agent';
        }
        $model = trim((string)($fields['model'] ?? ''));
        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT INTO memory_change_suggestions
            (user_id, action, status, content, target_memory_id, related_memory_ids, confidence, reason, payload, source, model, created_at, updated_at, applied_at)
            VALUES (:user_id, :action, 'pending', :content, :target_memory_id, :related_memory_ids, :confidence, :reason, :payload, :source, :model, :created_at, :updated_at, NULL)");
        $stmt->execute([
            ':user_id' => $userId,
            ':action' => $action,
            ':content' => $content,
            ':target_memory_id' => $targetMemoryId,
            ':related_memory_ids' => json_encode($related, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':confidence' => $confidence,
            ':reason' => $reason,
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ':source' => $source,
            ':model' => $model,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return $this->find((int)$this->pdo->lastInsertId(), $userId) ?: [];
    }

    public function find(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM memory_change_suggestions WHERE id = :id AND user_id = :user_id LIMIT 1');
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function listPending(int $userId, int $limit = 100): array {
        $limit = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare("SELECT * FROM memory_change_suggestions WHERE user_id = :user_id AND status = 'pending' ORDER BY confidence DESC, updated_at DESC, id DESC LIMIT {$limit}");
        $stmt->execute([':user_id' => $userId]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function listPendingAll(int $limit = 500): array {
        $limit = max(1, min(5000, $limit));
        $stmt = $this->pdo->query("SELECT * FROM memory_change_suggestions WHERE status = 'pending' ORDER BY confidence DESC, updated_at DESC, id DESC LIMIT {$limit}");
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function listBySource(int $userId, string $source, int $limit = 1000): array {
        $limit = max(1, min(5000, $limit));
        $stmt = $this->pdo->prepare("SELECT * FROM memory_change_suggestions
            WHERE user_id = :user_id AND source = :source
            ORDER BY id DESC
            LIMIT {$limit}");
        $stmt->execute([
            ':user_id' => $userId,
            ':source' => trim($source) !== '' ? trim($source) : 'agent',
        ]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function countPending(int $userId): int {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM memory_change_suggestions WHERE user_id = :user_id AND status = 'pending'");
        $stmt->execute([':user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    }

    public function countPendingAll(): int {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM memory_change_suggestions WHERE status = 'pending'")->fetchColumn();
    }

    public function markStatus(int $id, int $userId, string $status): ?array {
        $status = strtolower(trim($status));
        if (!in_array($status, ['pending', 'accepted', 'rejected', 'applied', 'skipped'], true)) {
            $status = 'pending';
        }
        $stmt = $this->pdo->prepare("UPDATE memory_change_suggestions
            SET status = :status, updated_at = :updated_at, applied_at = CASE WHEN :status2 IN ('applied','skipped') THEN :applied_at ELSE applied_at END
            WHERE id = :id AND user_id = :user_id");
        $now = app_now();
        $stmt->execute([
            ':status' => $status,
            ':status2' => $status,
            ':updated_at' => $now,
            ':applied_at' => $now,
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $this->find($id, $userId);
    }

    public static function normalizeAction(string $action): string {
        $action = strtolower(trim($action));
        return in_array($action, ['create', 'update', 'merge', 'rewrite', 'archive', 'skip', 'delete'], true) ? $action : 'create';
    }

    private function hydrate(array $row): array {
        foreach (['id', 'user_id', 'target_memory_id'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int)$row[$key];
            }
        }
        if (isset($row['confidence'])) {
            $row['confidence'] = (float)$row['confidence'];
        }
        foreach (['related_memory_ids', 'payload'] as $key) {
            $decoded = json_decode((string)($row[$key] ?? ($key === 'related_memory_ids' ? '[]' : '{}')), true);
            $row[$key] = is_array($decoded) ? $decoded : ($key === 'related_memory_ids' ? [] : []);
        }
        return $row;
    }
}
