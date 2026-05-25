<?php
/**
 * @file 003_create_user_system.php
 * @brief 迁移003：创建用户系统核心表（users、user_identity_links）
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 用户与权限阶段的核心数据表
 */

return new class() {
    /**
     * 执行迁移（创建用户系统表）
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function up(PDO $pdo): void {
        // 1. 用户主表
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE,
                email TEXT UNIQUE,
                password_hash TEXT NOT NULL,
                display_name TEXT,
                role TEXT NOT NULL DEFAULT 'user',
                status TEXT NOT NULL DEFAULT 'active',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                last_login_at DATETIME
            )
        ");

        // 2. 匿名身份关联表（用于匿名→登录数据迁移）
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_identity_links (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                client_id TEXT NOT NULL,
                linked_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(user_id, client_id),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        // 3. 系统配置表（注册开关、AI开关等）
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS system_settings (
                setting_key TEXT PRIMARY KEY,
                setting_value TEXT NOT NULL,
                value_type TEXT NOT NULL DEFAULT 'string',
                updated_by INTEGER,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 4. 索引
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_users_role ON users(role)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_users_status ON users(status)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_users_email ON users(email)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_identity_client ON user_identity_links(client_id)");

        // 5. 收藏表扩展（添加 user_id 和 owner_type 字段，支持用户收藏）
        // 检查列是否已存在（SQLite 不支持 IF NOT EXISTS 加列）
        $columns = $pdo->query("PRAGMA table_info(favorites)")->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');

        if (!in_array('user_id', $columnNames)) {
            $pdo->exec("ALTER TABLE favorites ADD COLUMN user_id INTEGER");
        }
        if (!in_array('owner_type', $columnNames)) {
            $pdo->exec("ALTER TABLE favorites ADD COLUMN owner_type TEXT DEFAULT 'client'");
        }

        // 6. 学习数据表（用户历史、笔记、进度）
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_history (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                client_id TEXT,
                keyword TEXT NOT NULL,
                viewed_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_notes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                client_id TEXT,
                keyword TEXT NOT NULL,
                note_content TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_progress (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                client_id TEXT,
                keyword TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'viewed',
                progress_score INTEGER NOT NULL DEFAULT 0,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 7. 学习数据索引
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_history_user ON user_history(user_id, viewed_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_notes_user_keyword ON user_notes(user_id, keyword)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_progress_user_keyword ON learning_progress(user_id, keyword)");

        // 8. 插入默认系统配置
        $defaultSettings = [
            ['auth.registration_enabled', AppConfig::bool('AUTH_REGISTRATION_ENABLED', true) ? '1' : '0', 'boolean'],
            ['ai.realtime_generation_enabled', '1', 'boolean'],
            ['ai.guest_usage_enabled', '1', 'boolean'],
            ['ai.daily_user_limit', '50', 'integer'],
            ['content.auto_publish_ai_generated', '0', 'boolean'],
            ['site.maintenance_mode', '0', 'boolean'],
        ];

        $stmt = $pdo->prepare(
            "INSERT OR IGNORE INTO system_settings (setting_key, setting_value, value_type) VALUES (?, ?, ?)"
        );
        foreach ($defaultSettings as $setting) {
            $stmt->execute($setting);
        }
    }

    /**
     * 回滚迁移
     *
     * @param PDO $pdo 数据库连接实例
     */
    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_progress_user_keyword");
        $pdo->exec("DROP INDEX IF EXISTS idx_notes_user_keyword");
        $pdo->exec("DROP INDEX IF EXISTS idx_history_user");
        $pdo->exec("DROP TABLE IF EXISTS learning_progress");
        $pdo->exec("DROP TABLE IF EXISTS user_notes");
        $pdo->exec("DROP TABLE IF EXISTS user_history");
        $pdo->exec("DROP TABLE IF EXISTS system_settings");
        $pdo->exec("DROP INDEX IF EXISTS idx_identity_client");
        $pdo->exec("DROP INDEX IF EXISTS idx_users_email");
        $pdo->exec("DROP INDEX IF EXISTS idx_users_status");
        $pdo->exec("DROP INDEX IF EXISTS idx_users_role");
        $pdo->exec("DROP TABLE IF EXISTS user_identity_links");
        $pdo->exec("DROP TABLE IF EXISTS users");
    }
};
