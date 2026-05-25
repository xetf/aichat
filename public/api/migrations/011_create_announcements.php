<?php
/**
 * @file 011_create_announcements.php
 * @brief 二期迁移：公告系统 — announcements + announcement_views
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS announcements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                content TEXT NOT NULL DEFAULT '',
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS announcement_views (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                announcement_id INTEGER NOT NULL,
                viewed_at DATETIME NOT NULL,
                UNIQUE(user_id, announcement_id),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                FOREIGN KEY (announcement_id) REFERENCES announcements(id) ON DELETE CASCADE
            )
        ");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS announcement_views");
        $pdo->exec("DROP TABLE IF EXISTS announcements");
    }
};
