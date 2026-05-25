<?php
// ============================================
// 移动端：图谱不在移动端展示，跳回首页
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
        <title>系统维护中 — 概念图谱</title>
        <style>
            body { font-family: sans-serif; background: #1a1a2e; color: #e0dce4;
                   display: flex; align-items: center; justify-content: center; min-height: 100vh; }
            .card { text-align: center; padding: 48px 40px;
                    background: rgba(255,255,255,0.04);
                    border: 1px solid rgba(255,255,255,0.08); border-radius: 16px; }
            h1 { font-size: 24px; margin-bottom: 16px; color: #c4b5e0; }
            p { font-size: 14px; color: #999; line-height: 1.8; }
        </style>
    </head>
    <body>
        <div class="card"><h1>系统维护中</h1><p>请稍后再访问。</p></div>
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
    <title>概念图谱 | Marx-Nexus</title>
    <!-- 与 index.php 等价的 CSS 栈：图谱页同样需要 panel/deep-dive/notes/path 等面板样式，
         以便点击节点时直接在当前页打开概念面板（与首页体验一致） -->
    <link rel="stylesheet" href="css/base.css">
    <link rel="stylesheet" href="css/panel.css">
    <link rel="stylesheet" href="css/deep-dive.css">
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
    <link rel="stylesheet" href="css/graph.css">
    <script src="js/vendor/echarts.min.js"></script>
</head>
<body>
    <!-- 顶栏视图切换（点击"思想星空"返回首页） -->
    <div id="view-switcher" class="view-switcher">
        <button class="view-switcher__btn" data-view="galaxy" type="button">思想星空</button>
        <button class="view-switcher__btn active" data-view="graph" type="button">概念图谱</button>
    </div>

    <!-- 图谱画布容器（独立页面，echarts 永远在正确尺寸下初始化） -->
    <div id="graph-container" class="graph-view"></div>

    <!-- 概念面板（与 index.php 一致，节点点击后弹出） -->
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

    <!-- 用户菜单挂载点 -->
    <div class="favorites-hub">
        <div id="user-menu-anchor"></div>
    </div>

    <!-- AI 加载提示（探索新概念时显示） -->
    <div id="ai-loading" class="ai-loading" style="display: none;">
        <div class="ai-loading__spinner"></div>
        <div class="ai-loading__text">正在进行深度搜索...</div>
    </div>

    <!-- 核心基础设施 -->
    <script src="js/core/config.js"></script>
    <script src="js/core/event-bus.js"></script>
    <script src="js/core/markdown-renderer.js"></script>

    <!-- 数据层 -->
    <script src="js/data/mock-data.js"></script>
    <script src="js/data/client-identity.js"></script>
    <script src="js/data/api-client.js"></script>
    <script src="js/data/stream-cache.js"></script>
    <script src="js/data/api-mock-interceptor.js"></script>

    <!-- 概念面板模块 -->
    <script src="js/modules/panel/panel-core.js"></script>
    <script src="js/modules/panel/panel-content.js"></script>
    <script src="js/modules/panel/panel-breadcrumb.js"></script>
    <script src="js/modules/panel/panel-favorite.js"></script>
    <script src="js/modules/panel/panel-animation.js"></script>

    <!-- 深度解析 + 追问 -->
    <script src="js/modules/deep-dive/deep-parse-view.js"></script>
    <script src="js/modules/deep-dive/chat-ui.js"></script>

    <!-- 收藏 / 历史 / 笔记 / 搜索 / 进度 / 学习路径 -->
    <script src="js/modules/favorites/favorites-view.js"></script>
    <script src="js/modules/favorites/favorites-controller.js"></script>
    <script src="js/modules/history/history-view.js"></script>
    <script src="js/modules/history/history-controller.js"></script>
    <script src="js/modules/notes/notes-controller.js"></script>
    <script src="js/modules/notes/notes-view.js"></script>
    <script src="js/modules/search/search-view.js"></script>
    <script src="js/modules/progress/progress-view.js"></script>
    <script src="js/modules/path/path-view.js"></script>
    <script src="js/modules/path/path-controller.js"></script>

    <!-- Auth -->
    <script src="js/modules/auth/auth-state.js"></script>
    <script src="js/modules/auth/auth-controller.js"></script>
    <script src="js/modules/auth/user-menu.js"></script>
    <script src="js/modules/announcement.js"></script>

    <!-- 概念图谱模块 -->
    <script src="js/modules/graph/graph-data-adapter.js"></script>
    <script src="js/modules/graph/graph-interaction.js"></script>
    <script src="js/modules/graph/graph-filters.js"></script>
    <script src="js/modules/graph/graph-view.js"></script>

    <!-- 视图切换控件 -->
    <script src="js/modules/view-switcher.js"></script>

    <!-- app.js：负责初始化所有 panel/notes/path 等模块 + 注册 BRANCH_CLICKED 等事件，
         并暴露 window.AppExplore 给图谱节点点击使用 -->
    <script src="js/app.js"></script>

    <!-- 页面入口：app.js 不会自启图谱，需要这里显式 init -->
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (window.AppGraphView) {
                AppGraphView.init();
            }
        });
    </script>
</body>
</html>
