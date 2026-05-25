<?php

class ChatMemoryV2ChangeLogRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function record(int $userId, string $action, int $memoryId = 0, int $suggestionId = 0, array $before = [], array $after = [], array $metadata = []): int {
        $stmt = $this->pdo->prepare("INSERT INTO memory_change_log
            (user_id, action, memory_id, suggestion_id, before_json, after_json, metadata, created_at)
            VALUES (:user_id, :action, :memory_id, :suggestion_id, :before_json, :after_json, :metadata, :created_at)");
        $stmt->execute([
            ':user_id' => $userId,
            ':action' => trim($action) !== '' ? trim($action) : 'unknown',
            ':memory_id' => max(0, $memoryId),
            ':suggestion_id' => max(0, $suggestionId),
            ':before_json' => json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ':after_json' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ':created_at' => app_now(),
        ]);
        return (int)$this->pdo->lastInsertId();
    }
}
