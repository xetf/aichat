<?php
/**
 * @file 004_enhance_user_history.php
 * @brief 迁移004：增强 user_history 表，支持双模式归属和来源追踪
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 为浏览历史功能补充 owner_type、source 字段和必要索引
 */

return new class() {
    /**
     * 执行迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function up(PDO $pdo): void {
        // 1. 检查并添加 owner_type 字段（与 favorites 表保持一致）
        $columns = $pdo->query("PRAGMA table_info(user_history)")->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');

        if (!in_array('owner_type', $columnNames)) {
            $pdo->exec("ALTER TABLE user_history ADD COLUMN owner_type TEXT DEFAULT 'anonymous'");
        }

        // 2. 检查并添加 source 字段（记录浏览来源）
        if (!in_array('source', $columnNames)) {
            $pdo->exec("ALTER TABLE user_history ADD COLUMN source TEXT DEFAULT 'node'");
        }

        // 3. 补充索引（按 owner 查询 + 去重查询）
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_history_owner ON user_history(user_id, client_id, owner_type, viewed_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_history_client ON user_history(client_id, viewed_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_history_keyword ON user_history(keyword, viewed_at)");
    }

    /**
     * 回滚迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_history_keyword");
        $pdo->exec("DROP INDEX IF EXISTS idx_history_client");
        $pdo->exec("DROP INDEX IF EXISTS idx_history_owner");
        // SQLite 不支持 DROP COLUMN，回滚时保留字段（不影响功能）
    }
};
