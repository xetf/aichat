<?php
/**
 * @file 025_add_chain_signature_to_qna_logs.php
 * @brief 迁移025：qna_logs 增加 chain_signature 列，按链路隔离追问历史
 *
 * 背景：
 *   qna_logs 原先按 (user_id, keyword) 拉历史并塞回 prompt，
 *   同一用户在不同链路下的追问会互相串味，AI 上下文跑偏。
 *
 * 设计：
 *   - 新增 chain_signature TEXT NOT NULL DEFAULT ''
 *   - 老数据 chain_signature 保持 ''，视为"无链路上下文"（前端按"沉底"策略处理，不展示给新链路）
 *   - 索引 (user_id, keyword, chain_signature) 加速按链路过滤
 */

return new class() {
    public function up(PDO $pdo): void {
        $columns = $pdo->query("PRAGMA table_info(qna_logs)")->fetchAll(PDO::FETCH_ASSOC);
        $names   = array_column($columns, 'name');

        if (!in_array('chain_signature', $names, true)) {
            $pdo->exec("ALTER TABLE qna_logs ADD COLUMN chain_signature TEXT NOT NULL DEFAULT ''");
        }

        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_qna_logs_user_keyword_chain
            ON qna_logs(user_id, keyword, chain_signature)
        ");
    }

    public function down(PDO $pdo): void {
        // SQLite 不支持 DROP COLUMN，仅清理索引
        $pdo->exec("DROP INDEX IF EXISTS idx_qna_logs_user_keyword_chain");
    }
};
