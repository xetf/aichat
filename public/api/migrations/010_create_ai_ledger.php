<?php
/**
 * @file 010_create_ai_ledger.php
 * @brief 二期迁移：AI 调用账本 — 7+1 模式（永久总量 + 近 7 天每日滚动）
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ai_call_totals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                call_type TEXT NOT NULL,
                call_count INTEGER NOT NULL DEFAULT 0,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(user_id, call_type),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ai_call_daily (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                stat_date TEXT NOT NULL,
                user_id INTEGER,
                call_type TEXT NOT NULL,
                call_count INTEGER NOT NULL DEFAULT 0,
                UNIQUE(stat_date, user_id, call_type),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_daily_date ON ai_call_daily(stat_date)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_daily_user ON ai_call_daily(user_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ai_totals_user ON ai_call_totals(user_id)");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_ai_totals_user");
        $pdo->exec("DROP INDEX IF EXISTS idx_ai_daily_user");
        $pdo->exec("DROP INDEX IF EXISTS idx_ai_daily_date");
        $pdo->exec("DROP TABLE IF EXISTS ai_call_daily");
        $pdo->exec("DROP TABLE IF EXISTS ai_call_totals");
    }
};
