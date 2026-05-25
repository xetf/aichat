<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_path_sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                mode TEXT NOT NULL DEFAULT 'standard',
                source_path_id INTEGER DEFAULT NULL,
                title TEXT DEFAULT NULL,
                messages_json TEXT NOT NULL DEFAULT '[]',
                path_data_json TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'draft',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
        ");

        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lps_user_status_updated ON learning_path_sessions(user_id, status, updated_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lps_user_mode ON learning_path_sessions(user_id, mode)");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS learning_path_sessions");
    }
};
