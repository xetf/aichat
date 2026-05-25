<?php
/**
 * @file 018_add_user_id_to_qna_logs.php
 * @brief 为 qna_logs 增加 user_id 字段，按用户隔离追问次数统计
 *
 * 背景：
 *   原表仅按 keyword 全局计数，导致 A 用户的追问历史占用 B 用户的配额；
 *   后台设置的 ai.qna_limit 也无法真正生效。
 *
 * 向后兼容：
 *   - 存量记录 user_id 保持 NULL，不参与新的按用户计数。
 *   - 旧记录仍保留，可通过 getQNAHistory 的历史查询读取（可选）。
 */

return new class() {
    public function up(PDO $pdo): void {
        $columns = $pdo->query("PRAGMA table_info(qna_logs)")->fetchAll(PDO::FETCH_ASSOC);
        $names   = array_column($columns, 'name');

        if (!in_array('user_id', $names, true)) {
            $pdo->exec("ALTER TABLE qna_logs ADD COLUMN user_id INTEGER");
        }

        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_qna_logs_user_keyword ON qna_logs(user_id, keyword)");
    }

    public function down(PDO $pdo): void {
        // SQLite 不支持 DROP COLUMN，只清理索引
        $pdo->exec("DROP INDEX IF EXISTS idx_qna_logs_user_keyword");
    }
};
