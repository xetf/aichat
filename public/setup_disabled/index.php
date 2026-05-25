<?php
/**
 * @file setup/index.php
 * @brief 安装向导 — 首次部署时自动引导用户完成系统初始化
 *
 * 检测逻辑：
 *   已安装 → 重定向到首页
 *   未安装 → 显示安装表单 → 写入 .env → 建库 → 迁移 → 创建管理员
 */

// ============================================
// 路径常量
// ============================================
define('SETUP_CODE_ROOT', dirname(__DIR__));
require_once SETUP_CODE_ROOT . '/api/classes/AppConfig.php';

define('SETUP_PROJECT_ROOT', AppConfig::detectAppRoot(SETUP_CODE_ROOT));
define('SETUP_PUBLIC_ROOT', realpath($_SERVER['DOCUMENT_ROOT'] ?? SETUP_CODE_ROOT) ?: SETUP_CODE_ROOT);
define('SETUP_PRIVATE_ROOT', SETUP_PROJECT_ROOT . '/private');
define('SETUP_ENV_FILE', SETUP_PROJECT_ROOT . '/.env');
define('SETUP_DATA_DIR', SETUP_PRIVATE_ROOT . '/data');
define('SETUP_DB_PATH', SETUP_DATA_DIR . '/marx_nexus.db');
define('SETUP_LOG_DIR', SETUP_PRIVATE_ROOT . '/storage/logs');

function setup_path_inside(string $path, string $parent): bool {
    $path = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    $parent = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $parent), DIRECTORY_SEPARATOR);
    return $path === $parent || str_starts_with($path . DIRECTORY_SEPARATOR, $parent . DIRECTORY_SEPARATOR);
}

function setup_can_write_to(string $dir): bool {
    if (!is_dir($dir)) {
        $parent = dirname($dir);
        while ($parent !== dirname($parent) && !is_dir($parent)) {
            $parent = dirname($parent);
        }
        return is_dir($parent) && is_writable($parent);
    }

    $testFile = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.mksx_write_test_' . bin2hex(random_bytes(4));
    $ok = @file_put_contents($testFile, 'ok') !== false;
    if ($ok) {
        @unlink($testFile);
    }
    return $ok;
}

function setup_open_basedir_allows(string $path): bool {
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
        if ($allowed === '.' || setup_path_inside($target, $allowed)) {
            return true;
        }
    }
    return false;
}

// ============================================
// 已安装检测：.env 存在 且 数据库存在 → 跳走
// ============================================
$installedDbPath = SETUP_DB_PATH;
if (file_exists(SETUP_ENV_FILE)) {
    AppConfig::init(SETUP_PROJECT_ROOT);
    $installedDbPath = AppConfig::path('DB_PATH', SETUP_DB_PATH);
}

if (file_exists(SETUP_ENV_FILE) && file_exists($installedDbPath)) {
    header('Location: /', true, 302);
    exit;
}

// ============================================
// 环境检查
// ============================================
$checks = [];
$phpMinVersion = '7.4';
$checks['php_version'] = [
    'pass'  => version_compare(PHP_VERSION, $phpMinVersion, '>='),
    'label' => "PHP 版本 ≥ {$phpMinVersion}",
    'value' => PHP_VERSION,
];
$checks['pdo_sqlite'] = [
    'pass'  => extension_loaded('pdo_sqlite') || extension_loaded('pdo_sqlite'),
    'label' => 'PDO SQLite 扩展',
    'value' => extension_loaded('pdo_sqlite') ? '已安装' : '未安装',
];
$checks['curl'] = [
    'pass'  => extension_loaded('curl'),
    'label' => 'cURL 扩展（AI 接口需要）',
    'value' => extension_loaded('curl') ? '已安装' : '未安装',
];
$checks['mbstring'] = [
    'pass'  => extension_loaded('mbstring'),
    'label' => 'MBString 扩展（推荐）',
    'value' => extension_loaded('mbstring') ? '已安装' : '未安装',
];
$checks['env_writable'] = [
    'pass'  => setup_can_write_to(SETUP_PROJECT_ROOT),
    'label' => '应用根目录可写（创建 .env）',
    'value' => setup_can_write_to(SETUP_PROJECT_ROOT) ? '可写' : '不可写',
];
$checks['json'] = [
    'pass'  => extension_loaded('json'),
    'label' => 'JSON 扩展',
    'value' => extension_loaded('json') ? '已安装' : '未安装',
];

$privateOutsideWebRoot = !setup_path_inside(SETUP_PRIVATE_ROOT, SETUP_PUBLIC_ROOT);
$checks['private_outside_webroot'] = [
    'pass'  => $privateOutsideWebRoot,
    'label' => 'private/ 不在 Web 运行目录内',
    'value' => $privateOutsideWebRoot ? '安全' : '危险：请把 1Panel/OpenResty 运行目录设为 public',
];
$openBaseAllowsAppRoot = setup_open_basedir_allows(SETUP_PROJECT_ROOT);
$checks['open_basedir_allows_app_root'] = [
    'pass'  => $openBaseAllowsAppRoot,
    'label' => 'open_basedir 允许访问应用根目录',
    'value' => $openBaseAllowsAppRoot ? '已允许' : '请在 1Panel PHP 设置中加入应用根目录',
];

// private/data 目录检测（更精确）
$dataWritable = setup_can_write_to(SETUP_DATA_DIR);
$checks['data_writable'] = [
    'pass'  => $dataWritable,
    'label' => 'private/data/ 目录可写',
    'value' => $dataWritable ? '可写' : '不可写',
];
$logWritable = setup_can_write_to(SETUP_LOG_DIR);
$checks['log_writable'] = [
    'pass'  => $logWritable,
    'label' => 'private/storage/logs/ 目录可写',
    'value' => $logWritable ? '可写' : '不可写',
];
$allPassed = true;
foreach ($checks as $c) { if (!$c['pass']) { $allPassed = false; break; } }

// ============================================
// 表单处理
// ============================================
$error = '';
$success = false;
$adminUser = '';
$adminPass = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $allPassed) {
    $apiKey    = trim($_POST['api_key'] ?? '');
    $adminUser = trim($_POST['admin_user'] ?? '');
    $adminPass = trim($_POST['admin_pass'] ?? '');
    $adminPass2 = trim($_POST['admin_pass2'] ?? '');

    // 校验
    if ($apiKey === '') {
        $error = '请输入 DeepSeek API Key';
    } elseif (strlen($adminUser) < 2 || strlen($adminUser) > 30) {
        $error = '管理员用户名需 2-30 个字符';
    } elseif (!preg_match('/^[a-zA-Z0-9_\x{4e00}-\x{9fa5}]+$/u', $adminUser)) {
        $error = '管理员用户名只能包含字母、数字、下划线和中文';
    } elseif (strlen($adminPass) < 8) {
        $error = '管理员密码至少 8 个字符';
    } elseif ($adminPass !== $adminPass2) {
        $error = '两次密码不一致';
    }

    if ($error === '') {
        try {
            // --- 1. 确保私有数据目录存在 ---
            if (!is_dir(SETUP_DATA_DIR)) {
                mkdir(SETUP_DATA_DIR, 0755, true);
            }
            if (!is_dir(SETUP_LOG_DIR)) {
                mkdir(SETUP_LOG_DIR, 0755, true);
            }

            // --- 2. 写入 .env（使用绝对路径，避免 PHP 工作目录不一致的问题）---
            $sessionSecret = bin2hex(random_bytes(32));

            // 自动检测 APP_URL
            $detectedUrl = 'http://localhost:8000';
            if (!empty($_SERVER['HTTP_HOST'])) {
                $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
                $detectedUrl = $protocol . $_SERVER['HTTP_HOST'];
            }

            $absoluteDbPath  = SETUP_DB_PATH;
            $absoluteLogPath = SETUP_LOG_DIR . '/app.log';

            $envContent = <<<ENV
# 思想星空 (Marx-Nexus) 配置文件
# 由安装向导自动生成（最后修改: {$detectedUrl}）

APP_ENV=production
APP_DEBUG=false
APP_URL={$detectedUrl}

# 数据库路径（绝对路径，安装时自动生成）
DB_PATH={$absoluteDbPath}
PRIVATE_ROOT={APP_ROOT}/private

# AI 配置
DEEPSEEK_API_KEY={$apiKey}
DEEPSEEK_BASE_URL=https://api.deepseek.com/chat/completions
DEEPSEEK_MODEL=deepseek-v4-flash
DEEPSEEK_THINKING=disabled
SSL_VERIFY=true

# 认证
AUTH_REGISTRATION_ENABLED=true
AUTH_SESSION_NAME=mksx_session
SESSION_SECRET={$sessionSecret}

# 日志（绝对路径，安装时自动生成）
LOG_PATH={$absoluteLogPath}
LOG_LEVEL=error
ENV;
            file_put_contents(SETUP_ENV_FILE, $envContent);

            // --- 3. 加载配置 ---
            AppConfig::init(SETUP_PROJECT_ROOT);

            // --- 4. 创建数据库连接 ---

            $pdo = new PDO('sqlite:' . SETUP_DB_PATH);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
            $pdo->exec('PRAGMA journal_mode=WAL');
            $pdo->exec('PRAGMA busy_timeout=5000');
            $pdo->exec('PRAGMA foreign_keys=ON');

            // --- 5. 执行全部迁移 ---
            $migrationDir = SETUP_CODE_ROOT . '/api/migrations';
            $migrationFiles = glob($migrationDir . '/*.php');
            sort($migrationFiles);

            // 先确保 schema_migrations 表存在（001 迁移的内容）
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS schema_migrations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    migration_name TEXT NOT NULL UNIQUE,
                    executed_at DATETIME DEFAULT CURRENT_TIMESTAMP
                )
            ");

            foreach ($migrationFiles as $file) {
                $name = pathinfo($file, PATHINFO_FILENAME);
                if ($name === '001_create_schema_migrations') continue;

                // 跳过已执行的迁移
                $chk = $pdo->prepare("SELECT 1 FROM schema_migrations WHERE migration_name = :n");
                $chk->execute([':n' => $name]);
                if ($chk->fetch()) continue;

                $migration = require $file;
                $pdo->beginTransaction();
                $migration->up($pdo);
                $pdo->prepare("INSERT OR IGNORE INTO schema_migrations (migration_name) VALUES (:n)")
                    ->execute([':n' => $name]);
                $pdo->commit();
            }

            // --- 6. 创建管理员 ---
            $adminHash = password_hash($adminPass, PASSWORD_DEFAULT);
            $pdo->prepare("
                INSERT INTO users (username, email, password_hash, display_name, role, status)
                VALUES (:u, :e, :h, :d, 'super_admin', 'active')
            ")->execute([
                ':u' => $adminUser,
                ':e' => $adminUser . '@marx-nexus.local',
                ':h' => $adminHash,
                ':d' => $adminUser,
            ]);

            $success = true;

        } catch (Exception $e) {
            // 安装失败，清理 .env
            if (file_exists(SETUP_ENV_FILE)) {
                @unlink(SETUP_ENV_FILE);
            }
            $error = '安装失败: ' . $e->getMessage();
        }
    }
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
<title>安装向导 — 思想星空</title>
<style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif;
        background: #0a0a1a; color: #e0d8c0; min-height: 100vh;
        display: flex; align-items: center; justify-content: center; padding: 20px;
    }
    .container { max-width: 520px; width: 100%; }
    .header { text-align: center; margin-bottom: 32px; }
    .header h1 { font-size: 28px; color: #f0c060; font-weight: 700; letter-spacing: 2px; }
    .header p { color: #888; margin-top: 8px; font-size: 14px; }

    .card {
        background: rgba(255,255,255,0.04); border: 1px solid rgba(240,192,96,0.2);
        border-radius: 12px; padding: 28px; margin-bottom: 16px;
    }
    .card h2 { font-size: 16px; color: #f0c060; margin-bottom: 16px; }

    .checks { list-style: none; }
    .checks li { display: flex; justify-content: space-between; padding: 6px 0; font-size: 13px; border-bottom: 1px solid rgba(255,255,255,0.05); }
    .checks .pass { color: #4caf50; font-weight: 600; }
    .checks .fail { color: #f44336; font-weight: 600; }
    .checks .val { color: #aaa; }

    .form-group { margin-bottom: 18px; }
    .form-group label { display: block; font-size: 13px; color: #aaa; margin-bottom: 5px; }
    .form-group input {
        width: 100%; padding: 10px 14px; font-size: 14px;
        background: rgba(255,255,255,0.06); border: 1px solid rgba(240,192,96,0.2);
        border-radius: 8px; color: #e0d8c0; outline: none; transition: border-color .2s;
        font-family: inherit;
    }
    .form-group input:focus { border-color: #f0c060; }
    .form-group .hint { font-size: 12px; color: #666; margin-top: 4px; }

    .btn {
        width: 100%; padding: 12px; font-size: 16px; font-weight: 600;
        background: linear-gradient(135deg, #f0c060, #d4a030); color: #1a1a2e;
        border: none; border-radius: 8px; cursor: pointer; letter-spacing: 1px;
        font-family: inherit; transition: opacity .2s;
    }
    .btn:hover { opacity: 0.9; }
    .btn:disabled { opacity: 0.4; cursor: not-allowed; }

    .error {
        background: rgba(244,67,54,0.12); border: 1px solid rgba(244,67,54,0.3);
        color: #f44336; padding: 12px 14px; border-radius: 8px; font-size: 14px; margin-bottom: 16px;
    }
    .success-box {
        background: rgba(76,175,80,0.12); border: 1px solid rgba(76,175,80,0.3);
        color: #4caf50; padding: 20px 24px; border-radius: 8px; text-align: center;
    }
    .success-box h2 { color: #4caf50; margin-bottom: 8px; font-size: 20px; }
    .success-box p { color: #aaa; font-size: 14px; margin-bottom: 4px; }
    .success-box .creds { background: rgba(0,0,0,0.3); padding: 12px; border-radius: 6px; margin: 16px 0; font-size: 14px; }
    .success-box .creds strong { color: #f0c060; }
    .success-box a {
        display: inline-block; margin-top: 16px; padding: 10px 32px;
        background: #f0c060; color: #1a1a2e; text-decoration: none;
        border-radius: 6px; font-weight: 600; font-size: 15px;
    }
    .tip { color: #666; font-size: 12px; margin-top: 16px; text-align: center; line-height: 1.6; }
</style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>思想星空</h1>
        <p>Marx-Nexus 安装向导</p>
    </div>

    <?php if ($success): ?>
        <div class="success-box">
            <h2>安装成功！</h2>
            <p>系统已初始化完成</p>
            <div class="creds">
                管理员账号：<strong><?php echo htmlspecialchars($adminUser); ?></strong><br>
                管理员密码：<strong><?php echo htmlspecialchars($adminPass); ?></strong><br>
                <span style="color:#888;font-size:12px;">请妥善保管，首次登录后建议修改密码</span>
            </div>
            <a href="/">进入网站首页</a>
            <br><a href="/admin/" style="display:inline-block;margin-top:8px;padding:8px 24px;background:transparent;color:#f0c060;border:1px solid #f0c060;border-radius:6px;text-decoration:none;font-size:13px;">进入后台管理</a>
            <br><a href="/setup/health.php" style="display:inline-block;margin-top:8px;padding:8px 24px;background:transparent;color:#4caf50;border:1px solid #4caf50;border-radius:6px;text-decoration:none;font-size:13px;">运行系统检测 →</a>
        </div>
    <?php else: ?>
        <!-- 环境检查 -->
        <div class="card">
            <h2>环境检查</h2>
            <ul class="checks">
                <?php foreach ($checks as $c): ?>
                <li>
                    <span><?php echo htmlspecialchars($c['label']); ?></span>
                    <span>
                        <span class="<?php echo $c['pass'] ? 'pass' : 'fail'; ?>"><?php echo $c['pass'] ? '✓' : '✗'; ?></span>
                        <span class="val"><?php echo htmlspecialchars($c['value']); ?></span>
                    </span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php if (!$allPassed): ?>
                <p style="color:#f44336;margin-top:12px;font-size:13px;">
                    请先安装缺失的扩展后再继续。<br>
                    Ubuntu/Debian: <code style="background:rgba(255,255,255,0.08);padding:2px 6px;border-radius:3px;">sudo apt install php-sqlite3 php-curl php-mbstring</code>
                </p>
            <?php endif; ?>
        </div>

        <?php if ($error): ?>
        <div class="error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($allPassed): ?>
        <!-- 配置表单 -->
        <form method="post" class="card">
            <h2>安装配置</h2>
            <div class="form-group">
                <label for="api_key">DeepSeek API Key *</label>
                <input type="text" id="api_key" name="api_key" required
                       placeholder="sk-xxxxxxxxxxxxxxxx"
                       value="<?php echo htmlspecialchars($_POST['api_key'] ?? ''); ?>">
                <div class="hint">申请地址: <a href="https://platform.deepseek.com/" target="_blank" style="color:#f0c060;">https://platform.deepseek.com/</a></div>
            </div>
            <div class="form-group">
                <label for="admin_user">管理员用户名 *</label>
                <input type="text" id="admin_user" name="admin_user" required
                       placeholder="admin"
                       value="<?php echo htmlspecialchars($_POST['admin_user'] ?? 'admin'); ?>">
                <div class="hint">2-30 个字符，字母/数字/中文</div>
            </div>
            <div class="form-group">
                <label for="admin_pass">管理员密码 *</label>
                <input type="password" id="admin_pass" name="admin_pass" required
                       placeholder="至少 8 个字符">
            </div>
            <div class="form-group">
                <label for="admin_pass2">确认密码 *</label>
                <input type="password" id="admin_pass2" name="admin_pass2" required
                       placeholder="再次输入密码">
            </div>
            <button type="submit" class="btn">开始安装</button>
        </form>
        <?php endif; ?>

        <p class="tip">
            安装完成后，/setup/ 页面将自动失效。<br>
            如遇问题请检查 private/storage/logs/app.log
        </p>
    <?php endif; ?>
</div>
</body>
</html>
