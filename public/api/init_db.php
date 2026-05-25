<?php
/**
 * @file init_db.php
 * @brief 数据库初始化脚本。创建 concept_nodes 和 qna_logs 两张表。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * 
 * @note 仅需运行一次。运行后 data/marx_nexus.db 自动生成。
 * 
 * @example
 * 命令行执行: php api/init_db.php
 */

require_once __DIR__ . '/config.php';

/**
 * 初始化SQLite数据库
 * 创建两张表并输出确认信息
 */
function initializeDatabase() {
    // 确保data目录存在
    $dataDir = dirname(DB_PATH);
    if (!is_dir($dataDir)) {
        if (!mkdir($dataDir, 0755, true)) {
            die(json_encode([
                'status' => 'error',
                'message' => '无法创建数据库目录: ' . $dataDir
            ], JSON_UNESCAPED_UNICODE));
        }
    }

    try {
        // 创建PDO连接（如果数据库文件不存在会自动创建）
        $pdo = new PDO('sqlite:' . DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // 创建主表 concept_nodes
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

        // 创建副表 qna_logs
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS qna_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                keyword TEXT NOT NULL,
                role TEXT NOT NULL,
                content TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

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

        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_favorites_owner_created_at
            ON favorites(owner_id, created_at DESC)
        ");

        echo json_encode([
            'status' => 'success',
            'message' => '数据库初始化成功',
            'data' => [
                'db_path' => DB_PATH,
                'tables' => ['concept_nodes', 'qna_logs', 'favorites']
            ]
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    } catch (PDOException $exception) {
        echo json_encode([
            'status' => 'error',
            'message' => '数据库初始化失败: ' . $exception->getMessage()
        ], JSON_UNESCAPED_UNICODE);
    }
}

// 执行初始化
initializeDatabase();
