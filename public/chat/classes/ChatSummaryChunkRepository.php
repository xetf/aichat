<?php

class ChatSummaryChunkRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function create(
        int $conversationId,
        int $userId,
        int $startMessageId,
        int $endMessageId,
        ?string $coveredStartAt,
        ?string $coveredEndAt,
        string $summary,
        string $promptVersion = 'structured-v1'
    ): array {
        $summary = trim($summary);
        if ($summary === '') {
            throw new InvalidArgumentException('摘要分块不能为空');
        }
        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT OR IGNORE INTO chat_summary_chunks
            (conversation_id, user_id, start_message_id, end_message_id, covered_start_at, covered_end_at, summary, prompt_version, created_at)
            VALUES (:conversation_id, :user_id, :start_message_id, :end_message_id, :covered_start_at, :covered_end_at, :summary, :prompt_version, :created_at)");
        $stmt->execute([
            ':conversation_id' => $conversationId,
            ':user_id' => $userId,
            ':start_message_id' => max(0, $startMessageId),
            ':end_message_id' => max(0, $endMessageId),
            ':covered_start_at' => $coveredStartAt,
            ':covered_end_at' => $coveredEndAt,
            ':summary' => $summary,
            ':prompt_version' => $promptVersion,
            ':created_at' => $now,
        ]);
        $id = (int)$this->pdo->lastInsertId();
        if ($id <= 0) {
            $stmt = $this->pdo->prepare("SELECT * FROM chat_summary_chunks
                WHERE conversation_id = :conversation_id AND user_id = :user_id AND start_message_id = :start_message_id AND end_message_id = :end_message_id
                LIMIT 1");
            $stmt->execute([
                ':conversation_id' => $conversationId,
                ':user_id' => $userId,
                ':start_message_id' => max(0, $startMessageId),
                ':end_message_id' => max(0, $endMessageId),
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: [];
        }
        return $this->find($id, $userId) ?: [];
    }

    public function listRecentForConversation(int $conversationId, int $userId, int $limit = 3): array {
        $limit = max(0, min($limit, 20));
        if ($limit <= 0) {
            return [];
        }
        $stmt = $this->pdo->prepare("SELECT id, conversation_id, user_id, start_message_id, end_message_id, covered_start_at, covered_end_at, summary, prompt_version, created_at
            FROM chat_summary_chunks
            WHERE conversation_id = :conversation_id AND user_id = :user_id
            ORDER BY end_message_id DESC, id DESC
            LIMIT {$limit}");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_reverse($rows);
    }

    public function find(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT id, conversation_id, user_id, start_message_id, end_message_id, covered_start_at, covered_end_at, summary, prompt_version, created_at
            FROM chat_summary_chunks
            WHERE id = :id AND user_id = :user_id
            LIMIT 1");
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
