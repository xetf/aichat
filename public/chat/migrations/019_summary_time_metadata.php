<?php

return new class() {
    public function up(PDO $pdo): void {
        $columns = $this->columns($pdo, 'chat_conversations');
        if (!in_array('summary_covered_start_at', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_conversations ADD COLUMN summary_covered_start_at TEXT DEFAULT NULL");
        }
        if (!in_array('summary_covered_end_at', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_conversations ADD COLUMN summary_covered_end_at TEXT DEFAULT NULL");
        }
        $pdo->exec("UPDATE chat_conversations
            SET summary_covered_start_at = created_at
            WHERE summary <> '' AND summary_covered_start_at IS NULL");
        $pdo->exec("UPDATE chat_conversations
            SET summary_covered_end_at = (
                SELECT m.created_at
                FROM chat_messages m
                WHERE m.id = chat_conversations.summary_message_id
                  AND m.conversation_id = chat_conversations.id
                  AND m.user_id = chat_conversations.user_id
                LIMIT 1
            )
            WHERE summary <> '' AND summary_covered_end_at IS NULL AND summary_message_id > 0");
        $pdo->exec("UPDATE chat_conversations
            SET summary_covered_end_at = summary_updated_at
            WHERE summary <> '' AND summary_covered_end_at IS NULL AND summary_updated_at IS NOT NULL");
    }

    public function down(PDO $pdo): void {
        // SQLite cannot drop columns safely across supported versions; keep data in place.
    }

    private function columns(PDO $pdo, string $table): array {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        $columns = [];
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $columns[] = (string)$row['name'];
        }
        return $columns;
    }
};
