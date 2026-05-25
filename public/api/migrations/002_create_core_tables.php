<?php
/**
 * @file 002_create_core_tables.php
 * @brief 迁移002：创建核心业务表（concept_nodes、qna_logs、favorites）
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 将 init_db.php 中的建表逻辑迁移为正式的迁移脚本
 */

return new class() {
    /**
     * 执行迁移（创建核心表）
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function up(PDO $pdo): void {
        // 1. 概念节点主表
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS concept_nodes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                keyword TEXT UNIQUE NOT NULL,
                base_explanation TEXT,
                deep_explanation TEXT,
                branches_json TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 2. 追问对话日志表
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS qna_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                keyword TEXT NOT NULL,
                role TEXT NOT NULL,
                content TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 3. 个人收藏表
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS favorites (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_id TEXT NOT NULL,
                keyword TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(owner_id, keyword),
                FOREIGN KEY(keyword) REFERENCES concept_nodes(keyword) ON DELETE CASCADE
            )
        ");

        // 4. 收藏索引（优化按用户查询收藏列表的性能）
        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_favorites_owner_created_at
            ON favorites(owner_id, created_at DESC)
        ");
    }

    /**
     * 回滚迁移（删除核心表）
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_favorites_owner_created_at");
        $pdo->exec("DROP TABLE IF EXISTS favorites");
        $pdo->exec("DROP TABLE IF EXISTS qna_logs");
        $pdo->exec("DROP TABLE IF EXISTS concept_nodes");
    }
};
