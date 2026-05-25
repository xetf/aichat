<?php
/**
 * @file 006_learning_paths.php
 * @brief 迁移006：学习路径功能 — learning_paths + learning_path_items 双表
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 支持用户通过 AI 对话生成学习路线，确认后持久化存储。
 * 每条路径包含有序的概念列表和学习理由。
 */

return new class() {
    /**
     * 执行迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function up(PDO $pdo): void {
        // 1. 学习路径主表
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_paths (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                title           TEXT    NOT NULL,
                goal            TEXT    NOT NULL,
                estimated_time  TEXT    DEFAULT '',
                owner_type      TEXT    NOT NULL DEFAULT 'user',
                owner_id        INTEGER NOT NULL,
                created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 2. 路径项表（每个概念一步）
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_path_items (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                path_id      INTEGER NOT NULL,
                order_index  INTEGER NOT NULL,
                keyword      TEXT    NOT NULL,
                reason       TEXT    NOT NULL,
                created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (path_id) REFERENCES learning_paths(id) ON DELETE CASCADE
            )
        ");

        // 3. 索引
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lp_owner   ON learning_paths(owner_id, owner_type)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lp_created  ON learning_paths(created_at DESC)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lpi_path    ON learning_path_items(path_id, order_index)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lpi_keyword ON learning_path_items(keyword)");
    }

    /**
     * 回滚迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS learning_path_items");
        $pdo->exec("DROP TABLE IF EXISTS learning_paths");
    }
};
