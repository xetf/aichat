<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_generation_runs (
            run_id TEXT NOT NULL PRIMARY KEY,
            conversation_id INTEGER NOT NULL,
            assistant_message_id INTEGER DEFAULT NULL,
            user_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'running' CHECK(status IN ('running', 'stopping', 'stopped', 'completed', 'failed')),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generation_runs_user_status ON chat_generation_runs(user_id, status, updated_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generation_runs_conversation ON chat_generation_runs(conversation_id, user_id, updated_at)');
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_generation_runs_conversation');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_generation_runs_user_status');
        $pdo->exec('DROP TABLE IF EXISTS chat_generation_runs');
    }
};
