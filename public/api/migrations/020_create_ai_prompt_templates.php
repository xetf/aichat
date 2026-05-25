<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ai_prompt_templates (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                prompt_key TEXT NOT NULL,
                name TEXT NOT NULL,
                content TEXT NOT NULL,
                is_active INTEGER NOT NULL DEFAULT 0,
                created_by INTEGER,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(created_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");

        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_prompt_templates_key ON ai_prompt_templates(prompt_key)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_prompt_templates_active ON ai_prompt_templates(prompt_key, is_active)");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS ai_prompt_templates");
    }
};
