<?php
/**
 * @file 005_enhance_user_notes.php
 * @brief 迁移005：增强 user_notes 表，支持双模式归属（与 history/favorites 一致）
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 为学习笔记功能补充 owner_type 字段和必要索引
 */

return new class() {
    /**
     * 执行迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function up(PDO $pdo): void {
        // 1. 检查并添加 owner_type 字段
        $columns = $pdo->query("PRAGMA table_info(user_notes)")->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');

        if (!in_array('owner_type', $columnNames)) {
            $pdo->exec("ALTER TABLE user_notes ADD COLUMN owner_type TEXT DEFAULT 'anonymous'");
        }

        // 2. 补充索引（按 owner 查询 + 关键词查询）
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notes_owner ON user_notes(user_id, client_id, owner_type)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notes_client ON user_notes(client_id, owner_type)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notes_keyword ON user_notes(keyword, owner_type)");
    }

    /**
     * 回滚迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_notes_keyword");
        $pdo->exec("DROP INDEX IF EXISTS idx_notes_client");
        $pdo->exec("DROP INDEX IF EXISTS idx_notes_owner");
        // SQLite 不支持 DROP COLUMN，回滚时保留字段（不影响功能）
    }
};
