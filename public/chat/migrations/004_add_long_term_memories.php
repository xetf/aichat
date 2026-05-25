<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_memories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            content TEXT NOT NULL,
            source TEXT NOT NULL DEFAULT 'manual',
            enabled INTEGER NOT NULL DEFAULT 1,
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_enabled ON chat_memories(user_id, enabled, deleted_at, updated_at)');
        $pdo->exec('UPDATE chat_conversations SET memory_enabled = 1 WHERE memory_enabled = 0');

        $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        foreach ([
            ['chat.memory_enabled', 'true', 'boolean'],
            ['chat.memory_limit', '20', 'integer'],
        ] as $setting) {
            $insert->execute([':key' => $setting[0], ':value' => $setting[1], ':type' => $setting[2]]);
        }
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DELETE FROM chat_settings WHERE setting_key IN ('chat.memory_enabled', 'chat.memory_limit')");
        $pdo->exec('DROP TABLE IF EXISTS chat_memories');
    }
};
