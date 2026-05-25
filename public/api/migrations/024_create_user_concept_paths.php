<?php
/**
 * @file 024_create_user_concept_paths.php
 * @brief 迁移024：创建 user_concept_paths 表（按 (user_id, keyword, chain_signature) 隔离的概念视图）
 *
 * 背景：
 *   原 concept_nodes 按 keyword 全局唯一存储 base_explanation / branches_json / deep_explanation。
 *   这导致同一个 keyword 在不同链路（git→仓库 vs 物流→仓库）下被强制共享同一份解释，
 *   分支推演也被首生成版本固化。
 *
 * 设计：
 *   - 每个用户在某条链路下访问某概念时，都会有独立的一行记录。
 *   - chain_signature 由后端统一计算（sha1(JSON.stringify(chain))），保证签名一致。
 *   - chain_json 保存完整链路（含末端自身），用于前端跨会话恢复面包屑。
 *   - first_visited_at / last_visited_at 用于"按 keyword 取最近一次访问的链路"以恢复面包屑。
 *
 * 兼容性：
 *   - concept_nodes 表保留作为 keyword registry / 全局星图 / 搜索快照 / 后台审核 兜底。
 *   - 旧 deep_explanation 字段不再被新生成路径写入，但保留可读，避免数据丢失。
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_concept_paths (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                keyword TEXT NOT NULL,
                chain_signature TEXT NOT NULL,
                chain_json TEXT NOT NULL,
                base_explanation TEXT NOT NULL DEFAULT '',
                branches_json TEXT NOT NULL DEFAULT '[]',
                deep_explanation TEXT NOT NULL DEFAULT '',
                first_visited_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_visited_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(user_id, keyword, chain_signature),
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        // 命中读：按 (user_id, keyword, chain_signature) 取一条记录（UNIQUE 已可命中索引）
        // 链路恢复读：按 (user_id, keyword) 找最近访问的链路 → 用 last_visited_at DESC
        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_ucp_user_keyword_recent
            ON user_concept_paths(user_id, keyword, last_visited_at DESC)
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_ucp_user_keyword_recent");
        $pdo->exec("DROP TABLE IF EXISTS user_concept_paths");
    }
};
