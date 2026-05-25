<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name TEXT NOT NULL UNIQUE,
            executed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL DEFAULT '新对话',
            system_prompt TEXT NOT NULL DEFAULT '',
            summary TEXT NOT NULL DEFAULT '',
            memory_enabled INTEGER NOT NULL DEFAULT 1,
            pinned INTEGER NOT NULL DEFAULT 0,
            archived INTEGER NOT NULL DEFAULT 0,
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            conversation_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            role TEXT NOT NULL CHECK(role IN ('system', 'user', 'assistant', 'tool')),
            content TEXT NOT NULL DEFAULT '',
            reasoning_content TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'completed' CHECK(status IN ('streaming', 'completed', 'failed', 'cancelled')),
            token_count INTEGER NOT NULL DEFAULT 0,
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY(conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_settings (
            setting_key TEXT NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL DEFAULT '',
            value_type TEXT NOT NULL DEFAULT 'string',
            updated_by INTEGER DEFAULT NULL,
            updated_at TEXT DEFAULT NULL
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_ai_provider (
            id INTEGER PRIMARY KEY CHECK(id = 1),
            name TEXT NOT NULL DEFAULT '聊天模型',
            provider_type TEXT NOT NULL DEFAULT 'openai_compatible',
            base_url TEXT NOT NULL DEFAULT '',
            api_key TEXT NOT NULL DEFAULT '',
            model TEXT NOT NULL DEFAULT '',
            extra_params TEXT NOT NULL DEFAULT '{}',
            extra_headers TEXT NOT NULL DEFAULT '{}',
            reasoning_effort TEXT NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            updated_by INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_usage_totals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER,
            call_type TEXT NOT NULL,
            call_count INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL,
            UNIQUE(user_id, call_type)
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_usage_daily (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            stat_date TEXT NOT NULL,
            user_id INTEGER,
            call_type TEXT NOT NULL,
            call_count INTEGER NOT NULL DEFAULT 0,
            UNIQUE(stat_date, user_id, call_type)
        )");

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_conversations_user_updated ON chat_conversations(user_id, deleted_at, archived, pinned, updated_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_conversation_id ON chat_messages(conversation_id, id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_user_id ON chat_messages(user_id, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_daily_user ON chat_usage_daily(user_id, stat_date)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_totals_user ON chat_usage_totals(user_id)');

        $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        foreach ([
            ['chat.enabled', 'true', 'boolean'],
            ['chat.daily_user_limit', '50', 'integer'],
            ['chat.recent_context_limit', '20', 'integer'],
        ] as $setting) {
            $insert->execute([':key' => $setting[0], ':value' => $setting[1], ':type' => $setting[2]]);
        }
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_usage_totals_user');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_usage_daily_user');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_messages_user_id');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_messages_conversation_id');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_conversations_user_updated');
        $pdo->exec('DROP TABLE IF EXISTS chat_usage_daily');
        $pdo->exec('DROP TABLE IF EXISTS chat_usage_totals');
        $pdo->exec('DROP TABLE IF EXISTS chat_ai_provider');
        $pdo->exec('DROP TABLE IF EXISTS chat_settings');
        $pdo->exec('DROP TABLE IF EXISTS chat_messages');
        $pdo->exec('DROP TABLE IF EXISTS chat_conversations');
    }
};
