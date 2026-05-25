<?php
/**
 * @file 013_create_ai_prompt_overrides.php
 * @brief 新增 AI 提示词自定义覆盖表。默认提示词由 PromptService 代码定义。
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ai_prompt_overrides (
                prompt_key TEXT PRIMARY KEY,
                content TEXT NOT NULL,
                updated_by INTEGER,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
            )
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS ai_prompt_overrides");
    }
};
