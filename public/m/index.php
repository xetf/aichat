<?php
require_once dirname(__DIR__) . '/api/classes/AppConfig.php';
$codeRoot = dirname(__DIR__);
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
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <title>思想星空</title>
    <link rel="stylesheet" href="css/mobile.css">
</head>
<body>

    <!-- 全局 Toast -->
    <div class="m-toast" id="m-toast"></div>

    <!-- 顶部标题栏 -->
    <header class="m-header" id="m-header">
        <h1 class="m-header__title">思想星空</h1>
    </header>

    <!-- 主内容区 -->
    <main class="m-main" id="m-main">

        <!-- 星空页 -->
        <section class="m-page m-page--active" id="page-starry" data-tab="starry"></section>

        <!-- 我的页 -->
        <section class="m-page" id="page-my" data-tab="my"></section>

        <!-- === Push 页面 === -->

        <!-- 概念面板 -->
        <section class="m-page m-page--push" id="page-concept"></section>

        <!-- 收藏 -->
        <section class="m-page m-page--push" id="page-favorites"></section>

        <!-- 历史 -->
        <section class="m-page m-page--push" id="page-history"></section>

        <!-- 学习进度 -->
        <section class="m-page m-page--push" id="page-progress"></section>

        <!-- 学习路径 -->
        <section class="m-page m-page--push" id="page-path"></section>

        <!-- 路径详情 -->
        <section class="m-page m-page--push" id="page-path-detail"></section>

        <!-- 个人中心 -->
        <section class="m-page m-page--push" id="page-profile"></section>

        <!-- 学习路径新建 -->
        <section class="m-page m-page--push" id="page-path-create"></section>

    </main>

    <!-- 底部导航栏 -->
    <nav class="m-nav" id="m-nav">
        <button class="m-nav__btn m-nav__btn--active" data-tab="starry">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 3l1.912 5.813a2 2 0 001.272 1.272L21 12l-5.813 1.912a2 2 0 00-1.272 1.272L12 21l-1.912-5.813a2 2 0 00-1.272-1.272L3 12l5.813-1.912a2 2 0 001.272-1.272L12 3z"/>
            </svg>
            <span>探索</span>
        </button>
        <button class="m-nav__btn" data-tab="my">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/>
                <circle cx="12" cy="7" r="4"/>
            </svg>
            <span>我的</span>
        </button>
    </nav>

    <!-- JS -->
    <script src="js/markdown.js"></script>
    <script src="js/api.js"></script>
    <script src="js/stream-cache.js"></script>
    <script src="js/auth.js"></script>
    <script src="js/router.js"></script>
    <script src="js/starry.js"></script>
    <script src="js/concept-panel.js"></script>
    <script src="js/my.js"></script>
    <script src="js/favorites.js"></script>
    <script src="js/history.js"></script>
    <script src="js/progress.js"></script>
    <script src="js/path.js"></script>
    <script src="js/path-create.js"></script>
    <script src="js/profile.js"></script>
    <script src="js/announcement.js"></script>
    <script src="js/app.js"></script>
</body>
</html>
