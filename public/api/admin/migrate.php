<?php
/**
 * @file api/admin/migrate.php
 * @brief Web 端数据库迁移 API — 仅 super_admin 可调用
 *
 * GET  /api/admin/migrate.php          查看迁移状态
 * POST /api/admin/migrate.php          执行操作
 *   body: { "action": "run" }          执行全部待执行迁移
 *   body: { "action": "rollback" }     回滚最后一个迁移
 */

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/Response.php';
require_once __DIR__ . '/../classes/AppConfig.php';
require_once __DIR__ . '/../classes/AppLogger.php';

Permission::requireSuperAdmin();

$method       = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$dbPath       = AppConfig::path('DB_PATH', APP_PRIVATE_ROOT . '/data/marx_nexus.db');
$migrationDir = realpath(__DIR__ . '/../migrations');

// ─── 工具函数 ────────────────────────────────────────────────

function web_migrate_pdo(string $dbPath): PDO
{
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->exec('PRAGMA foreign_keys=ON');
    return $pdo;
}

function web_migrate_ensure_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name TEXT NOT NULL UNIQUE,
            executed_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function web_migrate_get_executed(PDO $pdo): array
{
    $executed = [];
    $stmt = $pdo->query('SELECT migration_name, executed_at FROM schema_migrations ORDER BY id');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $executed[$row['migration_name']] = $row['executed_at'];
    }
    return $executed;
}

function web_migrate_all_files(string $migrationDir): array
{
    $files = glob($migrationDir . '/*.php') ?: [];
    sort($files);
    return $files;
}

// ─── GET: 迁移状态 ───────────────────────────────────────────

if ($method === 'GET') {
    try {
        $pdo = web_migrate_pdo($dbPath);
        web_migrate_ensure_table($pdo);

        $executed = web_migrate_get_executed($pdo);
        $files    = web_migrate_all_files($migrationDir);

        $migrations   = [];
        $pendingCount = 0;

        foreach ($files as $file) {
            $name       = pathinfo($file, PATHINFO_FILENAME);
            $isExecuted = isset($executed[$name]);

            $migrations[] = [
                'name'        => $name,
                'executed'    => $isExecuted,
                'executed_at' => $executed[$name] ?? null,
            ];

            if (!$isExecuted && $name !== '001_create_schema_migrations') {
                $pendingCount++;
            }
        }

        Response::success([
            'migrations'    => $migrations,
            'total'         => count($migrations),
            'pending_count' => $pendingCount,
            'db_path'       => basename($dbPath),
        ]);
    } catch (Exception $e) {
        AppLogger::error('WEB_MIGRATE_STATUS_ERROR', ['error' => $e->getMessage()]);
        Response::error('MIGRATE_ERROR', '读取迁移状态失败: ' . $e->getMessage());
    }
    exit;
}

// ─── POST: 执行操作 ──────────────────────────────────────────

if ($method === 'POST') {
    $raw    = file_get_contents('php://input');
    $body   = json_decode($raw, true) ?? [];
    $action = $body['action'] ?? '';

    // ── run: 执行所有待执行迁移 ──────────────────────────────
    if ($action === 'run') {
        try {
            $pdo = web_migrate_pdo($dbPath);
            web_migrate_ensure_table($pdo);

            $executed = web_migrate_get_executed($pdo);
            $files    = web_migrate_all_files($migrationDir);
            $ran      = [];

            foreach ($files as $file) {
                $name = pathinfo($file, PATHINFO_FILENAME);
                if ($name === '001_create_schema_migrations') continue;
                if (isset($executed[$name])) continue;

                $migration = require $file;

                $pdo->beginTransaction();
                try {
                    $migration->up($pdo);
                    $stmt = $pdo->prepare(
                        'INSERT OR IGNORE INTO schema_migrations (migration_name) VALUES (:name)'
                    );
                    $stmt->execute([':name' => $name]);
                    $pdo->commit();
                    $ran[] = $name;

                    AppLogger::info('WEB_MIGRATE_RUN', [
                        'migration' => $name,
                        'operator'  => $_SESSION['username'] ?? 'unknown',
                    ]);
                } catch (Exception $e) {
                    $pdo->rollBack();
                    AppLogger::error('WEB_MIGRATE_RUN_FAILED', [
                        'migration' => $name,
                        'error'     => $e->getMessage(),
                    ]);
                    Response::error('MIGRATE_FAILED', "迁移 {$name} 执行失败: " . $e->getMessage());
                    exit;
                }
            }

            if (empty($ran)) {
                Response::success(['executed' => [], 'count' => 0, 'message' => '所有迁移已是最新状态，无需执行']);
            } else {
                Response::success(['executed' => $ran, 'count' => count($ran)]);
            }
        } catch (Exception $e) {
            AppLogger::error('WEB_MIGRATE_ERROR', ['error' => $e->getMessage()]);
            Response::error('MIGRATE_ERROR', '迁移执行出错: ' . $e->getMessage());
        }
        exit;
    }

    // ── run_single: 执行单个迁移 ─────────────────────────────
    if ($action === 'run_single') {
        $name = $body['name'] ?? '';
        if ($name === '' || $name === '001_create_schema_migrations') {
            Response::error('INVALID_PARAM', '无效的迁移名称');
            exit;
        }

        $file = $migrationDir . '/' . $name . '.php';
        if (!file_exists($file)) {
            Response::error('MIGRATE_FILE_MISSING', "迁移文件不存在: {$name}.php");
            exit;
        }

        try {
            $pdo = web_migrate_pdo($dbPath);
            web_migrate_ensure_table($pdo);

            $executed = web_migrate_get_executed($pdo);
            if (isset($executed[$name])) {
                Response::error('ALREADY_EXECUTED', "迁移 {$name} 已执行过");
                exit;
            }

            $migration = require $file;
            $pdo->beginTransaction();
            try {
                $migration->up($pdo);
                $stmt = $pdo->prepare('INSERT OR IGNORE INTO schema_migrations (migration_name) VALUES (:name)');
                $stmt->execute([':name' => $name]);
                $pdo->commit();

                AppLogger::info('WEB_MIGRATE_RUN_SINGLE', [
                    'migration' => $name,
                    'operator'  => $_SESSION['username'] ?? 'unknown',
                ]);

                Response::success(['executed' => $name]);
            } catch (Exception $e) {
                $pdo->rollBack();
                AppLogger::error('WEB_MIGRATE_RUN_SINGLE_FAILED', ['migration' => $name, 'error' => $e->getMessage()]);
                Response::error('MIGRATE_FAILED', "迁移 {$name} 执行失败: " . $e->getMessage());
            }
        } catch (Exception $e) {
            Response::error('MIGRATE_ERROR', '迁移执行出错: ' . $e->getMessage());
        }
        exit;
    }

    // ── mark_executed: 标记为已完成（不实际执行） ──────────────
    if ($action === 'mark_executed') {
        $name = $body['name'] ?? '';
        if ($name === '' || $name === '001_create_schema_migrations') {
            Response::error('INVALID_PARAM', '无效的迁移名称');
            exit;
        }

        $file = $migrationDir . '/' . $name . '.php';
        if (!file_exists($file)) {
            Response::error('MIGRATE_FILE_MISSING', "迁移文件不存在: {$name}.php");
            exit;
        }

        try {
            $pdo = web_migrate_pdo($dbPath);
            web_migrate_ensure_table($pdo);

            $stmt = $pdo->prepare('INSERT OR IGNORE INTO schema_migrations (migration_name) VALUES (:name)');
            $stmt->execute([':name' => $name]);

            AppLogger::info('WEB_MIGRATE_MARK_EXECUTED', [
                'migration' => $name,
                'operator'  => $_SESSION['username'] ?? 'unknown',
            ]);

            Response::success(['marked' => $name]);
        } catch (Exception $e) {
            Response::error('MIGRATE_ERROR', '标记失败: ' . $e->getMessage());
        }
        exit;
    }

    // ── mark_all_executed: 一键标记所有为已完成 ────────────────
    if ($action === 'mark_all_executed') {
        try {
            $pdo = web_migrate_pdo($dbPath);
            web_migrate_ensure_table($pdo);

            $executed = web_migrate_get_executed($pdo);
            $files    = web_migrate_all_files($migrationDir);
            $marked   = [];

            foreach ($files as $file) {
                $name = pathinfo($file, PATHINFO_FILENAME);
                if ($name === '001_create_schema_migrations') continue;
                if (isset($executed[$name])) continue;

                $stmt = $pdo->prepare('INSERT OR IGNORE INTO schema_migrations (migration_name) VALUES (:name)');
                $stmt->execute([':name' => $name]);
                $marked[] = $name;
            }

            AppLogger::info('WEB_MIGRATE_MARK_ALL', [
                'count'    => count($marked),
                'operator' => $_SESSION['username'] ?? 'unknown',
            ]);

            Response::success(['marked' => $marked, 'count' => count($marked)]);
        } catch (Exception $e) {
            Response::error('MIGRATE_ERROR', '标记失败: ' . $e->getMessage());
        }
        exit;
    }

    // ── rollback: 回滚最后一个迁移 ───────────────────────────
    if ($action === 'rollback') {
        try {
            $pdo = web_migrate_pdo($dbPath);
            web_migrate_ensure_table($pdo);

            $stmt = $pdo->query(
                'SELECT migration_name FROM schema_migrations ORDER BY id DESC LIMIT 1'
            );
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                Response::error('MIGRATE_EMPTY', '没有可回滚的迁移记录');
                exit;
            }

            $name = $row['migration_name'];
            $file = $migrationDir . '/' . $name . '.php';

            if (!file_exists($file)) {
                Response::error('MIGRATE_FILE_MISSING', "迁移文件不存在: {$name}.php");
                exit;
            }

            $migration = require $file;

            $pdo->beginTransaction();
            try {
                $migration->down($pdo);
                $stmt = $pdo->prepare(
                    'DELETE FROM schema_migrations WHERE migration_name = :name'
                );
                $stmt->execute([':name' => $name]);
                $pdo->commit();

                AppLogger::warning('WEB_MIGRATE_ROLLBACK', [
                    'migration' => $name,
                    'operator'  => $_SESSION['username'] ?? 'unknown',
                ]);

                Response::success(['rolled_back' => $name]);
            } catch (Exception $e) {
                $pdo->rollBack();
                AppLogger::error('WEB_MIGRATE_ROLLBACK_FAILED', [
                    'migration' => $name,
                    'error'     => $e->getMessage(),
                ]);
                Response::error('ROLLBACK_FAILED', "回滚 {$name} 失败: " . $e->getMessage());
            }
        } catch (Exception $e) {
            AppLogger::error('WEB_MIGRATE_ERROR', ['error' => $e->getMessage()]);
            Response::error('MIGRATE_ERROR', '回滚操作出错: ' . $e->getMessage());
        }
        exit;
    }

    Response::error('INVALID_ACTION', '无效的操作类型');
    exit;
}

Response::error('METHOD_NOT_ALLOWED', '不支持的请求方法', 405);
