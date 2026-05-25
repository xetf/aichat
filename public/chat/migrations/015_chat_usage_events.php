<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_usage_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            stat_date TEXT NOT NULL,
            user_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL DEFAULT 0,
            message_id INTEGER NOT NULL DEFAULT 0,
            provider_id INTEGER NOT NULL DEFAULT 0,
            provider_name TEXT NOT NULL DEFAULT '',
            provider_type TEXT NOT NULL DEFAULT '',
            model TEXT NOT NULL DEFAULT '',
            call_type TEXT NOT NULL DEFAULT 'chat',
            status TEXT NOT NULL DEFAULT 'completed',
            prompt_tokens INTEGER NOT NULL DEFAULT 0,
            completion_tokens INTEGER NOT NULL DEFAULT 0,
            total_tokens INTEGER NOT NULL DEFAULT 0,
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_date_user ON chat_usage_events(stat_date, user_id, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_model ON chat_usage_events(stat_date, model, provider_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_created ON chat_usage_events(created_at)');
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_usage_events_date_user');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_usage_events_model');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_usage_events_created');
        $pdo->exec('DROP TABLE IF EXISTS chat_usage_events');
    }
};
