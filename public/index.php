<?php
// ============================================
// 移动端自动跳转
// ============================================
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$isMobile = preg_match('/Mobile|Android.*Mobile|iPhone|iPod/i', $ua);
if ($isMobile && !isset($_GET['desktop'])) {
    header('Location: /m/index.php');
    exit;
}

// ============================================
// 安装检测：未初始化时跳转到安装向导
// ============================================
require_once __DIR__ . '/api/classes/AppConfig.php';

$codeRoot = __DIR__;
$appRoot = AppConfig::detectAppRoot($codeRoot);
AppConfig::init($appRoot);

$privateRoot = AppConfig::path('PRIVATE_ROOT', $appRoot . '/private');
$envFile = $appRoot . '/.env';
$dbFile  = AppConfig::path('DB_PATH', $privateRoot . '/data/marx_nexus.db');
if (!file_exists($envFile) || !file_exists($dbFile)) {
    header('Location: /setup/', true, 302);
    exit;
}

session_name('mksx_session');
session_start();
if (empty($_SESSION['user_id'])) {
    header('Location: dl.html');
    exit;
}

// 维护模式检查：非管理员用户看到维护页面
require_once __DIR__ . '/api/classes/AuthService.php';
$role = $_SESSION['role'] ?? '';
$isAdmin = in_array($role, ['super_admin', 'content_admin']);
if (AuthService::isMaintenanceMode() && !$isAdmin) {
    http_response_code(503);
    ?>
    <!DOCTYPE html>
    <html lang="zh-CN">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>系统维护中 — 思想星空</title>
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
                font-family: -apple-system, BlinkMacSystemFont, sans-serif;
                background: #1a1a2e;
                display: flex; align-items: center; justify-content: center;
                min-height: 100vh; color: #e0dce4;
            }
            .maintenance-card {
                text-align: center;
                padding: 48px 40px;
                background: rgba(255,255,255,0.04);
                border: 1px solid rgba(255,255,255,0.08);
                border-radius: 16px;
                max-width: 440px;
            }
            .maintenance-card h1 { font-size: 24px; margin-bottom: 16px; color: #c4b5e0; }
            .maintenance-card p { font-size: 14px; color: #999; line-height: 1.8; }
        </style>
    </head>
    <body>
        <div class="maintenance-card">
            <h1>系统维护中</h1>
            <p>思想星空正在进行系统维护，<br>请稍后再访问。</p>
        </div>
    </body>
    </html>
    <?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>思想星空 | Marx-Nexus</title>
    <link rel="stylesheet" href="css/base.css">
    <link rel="stylesheet" href="css/starfield.css">
    <link rel="stylesheet" href="css/panel.css">
    <link rel="stylesheet" href="css/deep-dive.css">
    <link rel="stylesheet" href="css/console.css">
    <link rel="stylesheet" href="css/favorites.css">
    <link rel="stylesheet" href="css/animations.css">
    <link rel="stylesheet" href="css/auth.css">
    <link rel="stylesheet" href="css/history.css">
    <link rel="stylesheet" href="css/notes.css">
    <link rel="stylesheet" href="css/search.css">
    <link rel="stylesheet" href="css/progress.css">
    <link rel="stylesheet" href="css/path.css">
    <link rel="stylesheet" href="css/markdown.css">
    <link rel="stylesheet" href="css/view-switcher.css">
    <script src="js/vendor/echarts.min.js"></script>
</head>
<body>
    <!-- 顶栏视图切换控件（M4） -->
    <div id="view-switcher" class="view-switcher">
        <button class="view-switcher__btn active" data-view="galaxy" type="button">思想星空</button>
        <button class="view-switcher__btn" data-view="graph" type="button">概念图谱</button>
    </div>

    <div id="starfield-container" class="starfield"></div>
    <!-- 星空初始数据加载动画 -->
    <div id="starfield-loading" class="starfield-loading" style="display: none;">
        <div class="starfield-loading__spinner">
            <span class="starfield-loading__dot"></span>
            <span class="starfield-loading__dot"></span>
            <span class="starfield-loading__dot"></span>
        </div>
        <div class="starfield-loading__text">正在从数据库加载概念星图...</div>
    </div>
    <div id="panel-overlay" class="panel-overlay"></div>
    <div id="panel-container" class="panel">
        <div class="panel__header">
            <div class="panel__header__breadcrumb"></div>
            <div class="panel__header__actions">
                <button class="panel__header__favorite" id="panel-favorite-btn" type="button"></button>
                <button class="panel__header__note" id="panel-note-btn" type="button" title="学习笔记"><span class="panel__header__note__dot"></span>笔记</button>
                <button class="panel__header__deep-parse" id="deep-parse-btn" type="button"></button>
                <button class="panel__header__close" id="panel-close-btn" type="button">&times;</button>
            </div>
        </div>
        <div class="panel__body">
            <div class="panel__body__title"></div>
            <div class="panel__body__content"></div>
        </div>
        <div class="panel__footer">
            <div class="panel__footer__branches"></div>
            <button type="button" id="path-from-concept-btn" class="panel__path-btn" style="display:none;">基于此规划学习路线</button>
        </div>
        <div class="panel__deep-dive"></div>
    </div>
    <!-- 返回主页按钮（面板打开时显示） -->
    <button id="home-btn" class="home-btn" title="返回星空总览">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"></path>
            <polyline points="9 22 9 12 15 12 15 22"></polyline>
        </svg>
        <span>返回星空</span>
    </button>

    <div class="favorites-hub">
        <!-- 用户菜单/登录注册按钮 挂载点 -->
        <div id="user-menu-anchor"></div>
    </div>

    <div id="console-container" class="console">
        <input type="text" id="console-input" class="console__input" placeholder="输入你想深挖的概念...">
    </div>
    <!-- AI生成加载提示 -->
    <div id="ai-loading" class="ai-loading" style="display: none;">
        <div class="ai-loading__spinner"></div>
        <div class="ai-loading__text">正在进行深度搜索...</div>
    </div>
    <script src="js/core/config.js"></script>
    <script src="js/core/event-bus.js"></script>
    <script src="js/core/markdown-renderer.js"></script>
    <script src="js/data/mock-data.js"></script>
    <script src="js/data/client-identity.js"></script>
    <script src="js/data/api-client.js"></script>
    <script src="js/data/stream-cache.js"></script>
    <script src="js/data/api-mock-interceptor.js"></script>
    <script src="js/modules/starfield/starfield-renderer.js"></script>
    <script src="js/modules/starfield/starfield-interaction.js"></script>
    <script src="js/modules/starfield/starfield-node-manager.js"></script>
    <script src="js/modules/panel/panel-core.js"></script>
    <script src="js/modules/panel/panel-content.js"></script>
    <script src="js/modules/panel/panel-breadcrumb.js"></script>
    <script src="js/modules/panel/panel-favorite.js"></script>
    <script src="js/modules/panel/panel-animation.js"></script>
    <script src="js/modules/deep-dive/deep-parse-view.js"></script>
    <script src="js/modules/deep-dive/chat-ui.js"></script>
    <script src="js/modules/favorites/favorites-view.js"></script>
    <script src="js/modules/favorites/favorites-controller.js"></script>
    <script src="js/modules/history/history-view.js"></script>
    <script src="js/modules/history/history-controller.js"></script>
    <script src="js/modules/console/console-view.js"></script>
    <script src="js/modules/console/console-handler.js"></script>
    <!-- 学习笔记模块 -->
    <script src="js/modules/notes/notes-controller.js"></script>
    <script src="js/modules/notes/notes-view.js"></script>
    <!-- 全文搜索模块 -->
    <script src="js/modules/search/search-view.js"></script>
    <!-- 学习进度模块 -->
    <script src="js/modules/progress/progress-view.js"></script>
    <!-- AI 学习路径模块 -->
    <script src="js/modules/path/path-view.js"></script>
    <script src="js/modules/path/path-controller.js"></script>
    <!-- Auth 模块 -->
    <script src="js/modules/auth/auth-state.js"></script>
    <script src="js/modules/auth/auth-controller.js"></script>
    <script src="js/modules/auth/user-menu.js"></script>
    <script src="js/modules/announcement.js"></script>
    <!-- 顶栏视图切换控件（跳转到 graph.php） -->
    <script src="js/modules/view-switcher.js"></script>
    <script src="js/app.js"></script>
</body>
</html>
