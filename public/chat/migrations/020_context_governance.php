<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_summary_chunks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            conversation_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            start_message_id INTEGER NOT NULL DEFAULT 0,
            end_message_id INTEGER NOT NULL DEFAULT 0,
            covered_start_at TEXT DEFAULT NULL,
            covered_end_at TEXT DEFAULT NULL,
            summary TEXT NOT NULL DEFAULT '',
            prompt_version TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            UNIQUE(conversation_id, user_id, start_message_id, end_message_id)
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_summary_chunks_conversation ON chat_summary_chunks(conversation_id, user_id, end_message_id)');

        $columns = $this->columns($pdo, 'chat_memories');
        if (!in_array('memory_type', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN memory_type TEXT NOT NULL DEFAULT 'other'");
        }
        if (!in_array('confidence', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN confidence REAL NOT NULL DEFAULT 0.7");
        }
        if (!in_array('expires_at', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN expires_at TEXT DEFAULT NULL");
        }

        $pdo->exec("UPDATE chat_memories
            SET memory_type = CASE
                WHEN category LIKE '%偏好%' OR content LIKE '%偏好%' OR content LIKE '%喜欢%' OR content LIKE '%风格%' THEN 'preference'
                WHEN category LIKE '%项目%' OR content LIKE '%项目%' OR content LIKE '%代码库%' OR content LIKE '%系统%' THEN 'project'
                WHEN content LIKE '%今天%' OR content LIKE '%刚才%' OR content LIKE '%现在%' OR content LIKE '%正在%' OR content LIKE '%马上%' OR content LIKE '%心情%' OR content LIKE '%上课%' OR content LIKE '%开会%' THEN 'temporary_state'
                WHEN category LIKE '%事实%' OR content LIKE '%使用%' OR content LIKE '%设备%' THEN 'stable_fact'
                ELSE memory_type
            END
            WHERE memory_type = '' OR memory_type = 'other'");
        $pdo->exec("UPDATE chat_memories
            SET expires_at = datetime(updated_at, '+1 day')
            WHERE memory_type = 'temporary_state' AND (expires_at IS NULL OR expires_at = '')");

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_type_expiry ON chat_memories(user_id, enabled, deleted_at, memory_type, expires_at, updated_at)');

        $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        $insert->execute([':key' => 'chat.summary_chunk_context_limit', ':value' => '3', ':type' => 'integer']);
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DELETE FROM chat_settings WHERE setting_key = 'chat.summary_chunk_context_limit'");
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_summary_chunks_conversation');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_memories_user_type_expiry');
        $pdo->exec('DROP TABLE IF EXISTS chat_summary_chunks');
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
