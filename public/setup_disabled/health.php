<?php
/**
 * @file setup/health.php
 * @brief 系统健康检测 — 安装完成后运行，全面检查服务器环境
 *
 * 访问方式：浏览器打开 /setup/health.php
 * 也可在安装成功页面点击"运行系统检测"链接
 *
 * 本页面为只读检测，不修改任何数据。
 */

// ============================================
// 路径常量
// ============================================
define('HEALTH_CODE_ROOT', dirname(__DIR__));
require_once HEALTH_CODE_ROOT . '/api/classes/AppConfig.php';

define('HEALTH_PROJECT_ROOT', AppConfig::detectAppRoot(HEALTH_CODE_ROOT));
define('HEALTH_PUBLIC_ROOT', realpath($_SERVER['DOCUMENT_ROOT'] ?? HEALTH_CODE_ROOT) ?: HEALTH_CODE_ROOT);
define('HEALTH_PRIVATE_ROOT', HEALTH_PROJECT_ROOT . '/private');
define('HEALTH_ENV_FILE', HEALTH_PROJECT_ROOT . '/.env');

function health_path_inside(string $path, string $parent): bool {
    $path = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    $parent = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $parent), DIRECTORY_SEPARATOR);
    return $path === $parent || str_starts_with($path . DIRECTORY_SEPARATOR, $parent . DIRECTORY_SEPARATOR);
}

function health_open_basedir_allows(string $path): bool {
    $openBasedir = ini_get('open_basedir');
    if ($openBasedir === false || trim($openBasedir) === '') {
        return true;
    }

    $target = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    foreach (explode(PATH_SEPARATOR, $openBasedir) as $allowed) {
        $allowed = trim($allowed);
        if ($allowed === '') {
            continue;
        }
        $allowed = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $allowed), DIRECTORY_SEPARATOR);
        if ($allowed === '.' || health_path_inside($target, $allowed)) {
            return true;
        }
    }
    return false;
}

// ============================================
// 读取 .env（手动解析，不依赖项目类）
// ============================================
$envConfig = [];
if (file_exists(HEALTH_ENV_FILE)) {
    $lines = file(HEALTH_ENV_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        $eq = strpos($line, '=');
        if ($eq === false) continue;
        $envConfig[trim(substr($line, 0, $eq))] = trim(substr($line, $eq + 1));
    }
    AppConfig::init(HEALTH_PROJECT_ROOT);
}

// ============================================
// 检测项定义
// ============================================
$groups = [];

// ---- Group 1: PHP 环境 ----
$g1 = [];
$g1[] = check('PHP 版本', version_compare(PHP_VERSION, '7.4', '>='), PHP_VERSION);
$g1[] = check('PDO 扩展', extension_loaded('pdo'), '');
$g1[] = check('PDO SQLite 扩展', extension_loaded('pdo_sqlite'), '');
$g1[] = check('SQLite3 扩展', extension_loaded('sqlite3'), '');
$g1[] = check('cURL 扩展', extension_loaded('curl'), '');
$g1[] = check('JSON 扩展', extension_loaded('json'), '');
$g1[] = check('MBString 扩展', extension_loaded('mbstring'), mb_internal_encoding() ?: '未安装');
$g1[] = check('时区设置', date_default_timezone_get() === 'Asia/Shanghai', date_default_timezone_get());
$groups[] = ['title' => 'PHP 环境', 'items' => $g1];

// ---- Group 2: 配置文件 (.env) ----
$g2 = [];
$envExists = file_exists(HEALTH_ENV_FILE);
$g2[] = check('.env 文件存在', $envExists, $envExists ? HEALTH_ENV_FILE : '缺失');

if ($envExists) {
    $dbPath = AppConfig::path('DB_PATH', HEALTH_PRIVATE_ROOT . '/data/marx_nexus.db');
    $g2[] = check('DB_PATH 已配置', !empty($dbPath), $dbPath ?: '未配置');
    if (!empty($dbPath)) {
        $g2[] = check('数据库文件存在', file_exists($dbPath), $dbPath);
        if (file_exists($dbPath)) {
            $g2[] = check('数据库文件可读', is_readable($dbPath), '');
            $g2[] = check('数据库文件可写', is_writable($dbPath), '');
        }
    }
    $g2[] = check('DEEPSEEK_API_KEY 已配置', !empty($envConfig['DEEPSEEK_API_KEY'] ?? ''), '');
    $g2[] = check('SESSION_SECRET 已配置', !empty($envConfig['SESSION_SECRET'] ?? ''), '');
    $g2[] = check('APP_URL 已配置', !empty($envConfig['APP_URL'] ?? ''), $envConfig['APP_URL'] ?? '未配置');

    // 检查 DB_PATH 是否为绝对路径
    $dbPathVal = $dbPath;
    $isAbsolute = $dbPathVal !== '' && (str_starts_with($dbPathVal, '/') || preg_match('/^[A-Za-z]:\\\\/', $dbPathVal) === 1);
    $g2[] = check('DB_PATH 为绝对路径', $isAbsolute, $isAbsolute ? '是' : '否（相对路径可能导致问题）');
} else {
    $g2[] = check('DB_PATH 已配置', false, '无法检测');
    $g2[] = check('DEEPSEEK_API_KEY 已配置', false, '无法检测');
    $g2[] = check('SESSION_SECRET 已配置', false, '无法检测');
    $g2[] = check('APP_URL 已配置', false, '无法检测');
    $g2[] = check('DB_PATH 为绝对路径', false, '无法检测');
}
$groups[] = ['title' => '配置文件', 'items' => $g2];

// ---- Group 3: 目录权限 ----
$g3 = [];
$dataDir = HEALTH_PRIVATE_ROOT . '/data';
$logDir = HEALTH_PRIVATE_ROOT . '/storage/logs';
$privateOutsideWebRoot = !health_path_inside(HEALTH_PRIVATE_ROOT, HEALTH_PUBLIC_ROOT);
$openBaseAllowsAppRoot = health_open_basedir_allows(HEALTH_PROJECT_ROOT);

$g3[] = check('Web 运行目录', true, HEALTH_PUBLIC_ROOT);
$g3[] = check('应用根目录', true, HEALTH_PROJECT_ROOT);
$g3[] = check('private/ 不在 Web 运行目录内', $privateOutsideWebRoot, $privateOutsideWebRoot ? '安全' : '危险：请把 1Panel/OpenResty 运行目录设为 public');
$g3[] = check('open_basedir 允许访问应用根目录', $openBaseAllowsAppRoot, $openBaseAllowsAppRoot ? '已允许' : '请在 1Panel PHP 设置中加入应用根目录');
$g3[] = check('private/data/ 目录存在', is_dir($dataDir), $dataDir);
$g3[] = check('private/data/ 目录可写', is_dir($dataDir) && is_writable($dataDir), is_dir($dataDir) && is_writable($dataDir) ? '可写' : '不可写');
$g3[] = check('private/storage/logs/ 目录存在', is_dir($logDir), $logDir);
$g3[] = check('private/storage/logs/ 目录可写', is_dir($logDir) && is_writable($logDir), is_dir($logDir) && is_writable($logDir) ? '可写' : '不可写');
$g3[] = check('应用根目录可写', is_writable(HEALTH_PROJECT_ROOT), '（安装后建议改为只读）');
$groups[] = ['title' => '目录权限', 'items' => $g3];

// ---- Group 4: 数据库 ----
$g4 = [];
$dbPathVal = $envExists ? AppConfig::path('DB_PATH', HEALTH_PRIVATE_ROOT . '/data/marx_nexus.db') : '';

if ($envExists && !empty($dbPathVal) && file_exists($dbPathVal)) {
    try {
        $pdo = new PDO('sqlite:' . $dbPathVal, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $g4[] = check('数据库连接', true, '连接成功');

        // 获取所有表
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        $g4[] = check('数据库表查询', true, count($tables) . ' 个表');

        // 检查核心表
        $requiredTables = ['concept_nodes', 'users', 'user_history', 'system_settings', 'concept_metadata', 'schema_migrations'];
        $missingTables = array_diff($requiredTables, $tables);
        $g4[] = check('核心表完整', empty($missingTables), empty($missingTables) ? '全部存在' : '缺失: ' . implode(', ', $missingTables));

        // 检查迁移状态
        $migrated = $pdo->query("SELECT migration_name FROM schema_migrations ORDER BY migration_name")->fetchAll(PDO::FETCH_COLUMN);
        $migrationCount = count($migrated);
        // 统计迁移文件数
        $migrationFiles = glob(HEALTH_CODE_ROOT . '/api/migrations/*.php');
        $fileCount = count($migrationFiles);
        $migrateOk = $migrationCount >= ($fileCount - 1); // 减去 001_create_schema_migrations
        $g4[] = check('迁移完整性', $migrateOk, "已执行 {$migrationCount} 个迁移（共 " . ($fileCount - 1) . " 个）");

        // 检查用户表是否有数据
        $userCount = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
        $g4[] = check('用户账号', $userCount > 0, "{$userCount} 个用户");

        // 检查 WAL 模式
        $journalMode = $pdo->query("PRAGMA journal_mode")->fetchColumn();
        $g4[] = check('WAL 模式', $journalMode === 'wal', $journalMode);

        // 检查概念数量
        $conceptCount = $pdo->query("SELECT COUNT(*) FROM concept_nodes")->fetchColumn();
        $g4[] = check('概念数据', $conceptCount > 0, "{$conceptCount} 个概念");

        $pdo = null;
    } catch (Exception $e) {
        $g4[] = check('数据库连接', false, '失败: ' . $e->getMessage());
    }
} else {
    $g4[] = check('数据库连接', false, '数据库文件不存在或 .env 未配置');
}
$groups[] = ['title' => '数据库', 'items' => $g4];

// ---- Group 5: AI 配置 ----
$g5 = [];
$apiKey = $envConfig['DEEPSEEK_API_KEY'] ?? '';
$g5[] = check('API Key 已配置', !empty($apiKey), empty($apiKey) ? '未配置，AI 功能不可用' : substr($apiKey, 0, 8) . '****');

if (!empty($apiKey)) {
    // 尝试 API 连通性检测
    $baseUrl = $envConfig['DEEPSEEK_BASE_URL'] ?? 'https://api.deepseek.com/chat/completions';
    $model = $envConfig['DEEPSEEK_MODEL'] ?? 'deepseek-v4-flash';
    $g5[] = check('API 地址配置', !empty($baseUrl), $baseUrl);
    $g5[] = check('模型配置', !empty($model), $model);
    $g5[] = check('SSL 验证', ($envConfig['SSL_VERIFY'] ?? 'true') !== 'false', $envConfig['SSL_VERIFY'] ?? 'true');

    // 可选：实际 API 连通性检测
    $apiReachable = false;
    $apiError = '';
    try {
        $ch = curl_init($baseUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => ($envConfig['SSL_VERIFY'] ?? 'true') !== 'false',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['model' => $model, 'messages' => [['role' => 'user', 'content' => 'ping']], 'max_tokens' => 1]),
        ]);
        if (!empty($apiKey)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey]);
        }
        $resp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $apiReachable = $httpCode !== 0;
        if (!$apiReachable) {
            $apiError = '连接超时或被拒（服务器可能无法访问外网）';
        } elseif ($httpCode === 401) {
            $apiReachable = true;
            $apiError = 'API 已连通但 Key 无效（HTTP 401）';
        } elseif ($httpCode === 200) {
            $apiError = '连通正常';
        } else {
            $apiError = "HTTP {$httpCode}";
        }
    } catch (Exception $e) {
        $apiError = $e->getMessage();
    }
    $g5[] = check('API 连通性检测', $apiReachable, $apiError ?: '正常');
}
$groups[] = ['title' => 'AI 配置', 'items' => $g5];

// ---- 统计数据 ----
$totalItems = 0;
$passItems = 0;
foreach ($groups as $group) {
    foreach ($group['items'] as $item) {
        $totalItems++;
        if ($item['pass']) $passItems++;
    }
}

// ============================================
// 辅助函数
// ============================================
function check(string $label, bool $pass, string $detail = ''): array {
    return ['label' => $label, 'pass' => $pass, 'detail' => $detail];
}

// ============================================
// 渲染页面
// ============================================
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>系统健康检测 — 思想星空</title>
<style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif;
        background: #0a0a1a; color: #e0d8c0; min-height: 100vh; padding: 20px;
    }
    .container { max-width: 700px; margin: 0 auto; }
    .header { text-align: center; margin-bottom: 32px; padding-top: 20px; }
    .header h1 { font-size: 28px; color: #f0c060; font-weight: 700; letter-spacing: 2px; }
    .header p { color: #888; margin-top: 8px; font-size: 14px; }

    .summary {
        background: rgba(255,255,255,0.04);
        border: 1px solid rgba(240,192,96,0.2);
        border-radius: 12px; padding: 20px 24px; margin-bottom: 24px;
        display: flex; justify-content: space-around; text-align: center;
    }
    .summary-item { }
    .summary-num { font-size: 32px; font-weight: 700; }
    .summary-label { font-size: 12px; color: #888; margin-top: 4px; }
    .summary .total .summary-num { color: #e0d8c0; }
    .summary .pass .summary-num { color: #4caf50; }
    .summary .fail .summary-num { color: #f44336; }

    .group {
        background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.06);
        border-radius: 12px; margin-bottom: 16px; overflow: hidden;
    }
    .group-title {
        padding: 12px 20px; font-size: 14px; font-weight: 600; color: #f0c060;
        background: rgba(240,192,96,0.06); border-bottom: 1px solid rgba(255,255,255,0.04);
    }
    .group-body { padding: 4px 0; }
    .item {
        display: flex; align-items: center; padding: 8px 20px;
        border-bottom: 1px solid rgba(255,255,255,0.03); font-size: 13px;
    }
    .item:last-child { border-bottom: none; }
    .item .icon { width: 20px; margin-right: 10px; font-size: 14px; text-align: center; }
    .item .icon.pass { color: #4caf50; }
    .item .icon.fail { color: #f44336; }
    .item .label { flex: 1; }
    .item .detail { color: #888; font-size: 12px; max-width: 360px; text-align: right; word-break: break-all; }
    .item .detail.path { color: #666; font-family: monospace; font-size: 11px; }

    .actions { text-align: center; margin: 24px 0; }
    .actions a {
        display: inline-block; padding: 10px 32px;
        background: linear-gradient(135deg, #f0c060, #d4a030); color: #1a1a2e;
        border-radius: 6px; text-decoration: none; font-weight: 600; font-size: 15px; margin: 4px;
    }
    .actions a.sec {
        background: transparent; color: #f0c060; border: 1px solid rgba(240,192,96,0.3);
    }
    .footer { text-align: center; color: #555; font-size: 12px; margin: 32px 0 20px; }
</style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>系统健康检测</h1>
        <p>Marx-Nexus 全面环境检查</p>
    </div>

    <div class="summary">
        <div class="summary-item total">
            <div class="summary-num"><?php echo $totalItems; ?></div>
            <div class="summary-label">检测项</div>
        </div>
        <div class="summary-item pass">
            <div class="summary-num"><?php echo $passItems; ?></div>
            <div class="summary-label">通过</div>
        </div>
        <div class="summary-item fail">
            <div class="summary-num"><?php echo $totalItems - $passItems; ?></div>
            <div class="summary-label">失败</div>
        </div>
        <div class="summary-item" style="border-left:1px solid rgba(255,255,255,0.08);padding-left:20px;">
            <div class="summary-num" style="color:<?php echo $passItems === $totalItems ? '#4caf50' : '#f44336'; ?>;font-size:28px;">
                <?php echo $passItems === $totalItems ? '✓ 正常' : '✗ 有异常'; ?>
            </div>
            <div class="summary-label">整体状态</div>
        </div>
    </div>

    <?php foreach ($groups as $group): ?>
    <div class="group">
        <div class="group-title"><?php echo htmlspecialchars($group['title']); ?></div>
        <div class="group-body">
            <?php foreach ($group['items'] as $item): ?>
            <div class="item">
                <div class="icon <?php echo $item['pass'] ? 'pass' : 'fail'; ?>">
                    <?php echo $item['pass'] ? '✓' : '✗'; ?>
                </div>
                <div class="label"><?php echo htmlspecialchars($item['label']); ?></div>
                <div class="detail <?php echo str_contains($item['detail'], '/') ? 'path' : ''; ?>">
                    <?php echo htmlspecialchars($item['detail']); ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endforeach; ?>

    <div class="actions">
        <a href="javascript:location.reload()">重新检测</a>
        <a href="/" class="sec">进入首页</a>
        <a href="/admin/" class="sec">进入后台</a>
    </div>

    <div class="footer">
        此页面仅读取系统信息，不修改任何数据。如遇问题请检查服务器日志。
    </div>
</div>
</body>
</html>
