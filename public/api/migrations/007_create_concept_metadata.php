<?php
/**
 * @file 007_create_concept_metadata.php
 * @brief 迁移007：concept_metadata 扩展表 + 回填现有概念为 published
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 为 concept_nodes 表添加扩展元数据支持，实现概念状态/来源追踪。
 * 自动将现有 concept_nodes 记录回填为 published 状态。
 */

return new class() {
    /**
     * 执行迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS concept_metadata (
                keyword TEXT PRIMARY KEY,
                status TEXT NOT NULL DEFAULT 'draft',
                source TEXT NOT NULL DEFAULT 'manual',
                aliases_json TEXT,
                tags_json TEXT,
                difficulty TEXT,
                reviewed_by INTEGER,
                reviewed_at DATETIME,
                published_at DATETIME,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (keyword) REFERENCES concept_nodes(keyword) ON DELETE CASCADE
            )
        ");
        $pdo->exec("
            INSERT OR IGNORE INTO concept_metadata (keyword, status, source, published_at, updated_at)
            SELECT keyword, 'published', 'manual', created_at, CURRENT_TIMESTAMP
            FROM concept_nodes
        ");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cm_status ON concept_metadata(status)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cm_source ON concept_metadata(source)");
    }

    /**
     * 回滚迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_cm_source");
        $pdo->exec("DROP INDEX IF EXISTS idx_cm_status");
        $pdo->exec("DROP TABLE IF EXISTS concept_metadata");
    }
};
