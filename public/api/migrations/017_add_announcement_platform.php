<?php
/**
 * @file 017_add_announcement_platform.php
 * @brief 为 announcements 表增加 platform 字段，区分 pc / mobile 公告
 *
 * 向后兼容：存量公告默认归为 'pc'。
 */

return new class() {
    public function up(PDO $pdo): void {
        $columns = $pdo->query("PRAGMA table_info(announcements)")->fetchAll(PDO::FETCH_ASSOC);
        $names   = array_column($columns, 'name');
        if (!in_array('platform', $names)) {
            $pdo->exec("ALTER TABLE announcements ADD COLUMN platform TEXT NOT NULL DEFAULT 'pc'");
        }
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_announcements_platform ON announcements(platform, is_active)");
    }

    public function down(PDO $pdo): void {
        // SQLite 不支持 DROP COLUMN，跳过
        $pdo->exec("DROP INDEX IF EXISTS idx_announcements_platform");
    }
};
