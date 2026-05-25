<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_image_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL,
            message_id INTEGER NOT NULL,
            role TEXT NOT NULL DEFAULT '',
            source TEXT NOT NULL DEFAULT '',
            original_name TEXT NOT NULL DEFAULT '',
            mime TEXT NOT NULL DEFAULT 'image/png',
            ext TEXT NOT NULL DEFAULT 'png',
            size_bytes INTEGER NOT NULL DEFAULT 0,
            width INTEGER NOT NULL DEFAULT 0,
            height INTEGER NOT NULL DEFAULT 0,
            sha256 TEXT NOT NULL DEFAULT '',
            relative_path TEXT NOT NULL DEFAULT '',
            public_token TEXT NOT NULL DEFAULT '',
            remote_url TEXT NOT NULL DEFAULT '',
            revised_prompt TEXT NOT NULL DEFAULT '',
            metadata TEXT NOT NULL DEFAULT '{}',
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_image_assets_user ON chat_image_assets(user_id, deleted_at, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_image_assets_message ON chat_image_assets(message_id, user_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_image_assets_sha ON chat_image_assets(user_id, sha256)');
    }

    public function down(PDO $pdo): void {
    }
};
