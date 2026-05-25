<?php
/**
 * @file 001_create_schema_migrations.php
 * @brief 迁移001：创建 schema_migrations 迁移记录表
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 此表用于记录所有已执行的迁移，防止重复执行
 */

return new class() {
    /**
     * 执行迁移（创建表）
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS schema_migrations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                migration_name TEXT NOT NULL UNIQUE,
                executed_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    /**
     * 回滚迁移（删除表）
     * 注意：生产环境通常不建议回滚此表
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS schema_migrations");
    }
};
