<?php
/**
 * @file admin/includes/layout.php
 * @brief 后台布局组件 — 页面头部/侧栏/底部渲染
 */

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/nav.php';
require_once __DIR__ . '/flash.php';

function page_header(string $title, string $activeNav = 'dashboard'): void
{
    $csrfMeta = csrf_token();
    $siteName = '思想星空 · 管理后台';
    $flashHtml = flash_render();
    $adminRole = ADMIN_ROLE;
    $adminUsername = ADMIN_USERNAME;
    echo <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{$csrfMeta}">
    <title>{$title} — {$siteName}</title>
    <link rel="stylesheet" href="/admin/assets/admin.css">
    <script src="/admin/assets/admin.js"></script>
</head>
<body class="admin-body">
<header class="admin-topbar">
    <button type="button" class="topbar-menu-btn" id="topbar-menu-btn" aria-label="菜单">
        <span></span><span></span><span></span>
    </button>
    <div class="topbar-brand">{$siteName}</div>
    <div class="topbar-user">
        <span class="topbar-role">[{$adminRole}]</span>
        <span class="topbar-username">{$adminUsername}</span>
        <a href="/admin/logout.php" class="topbar-logout">退出</a>
    </div>
</header>
<div class="admin-sidebar-backdrop" id="admin-sidebar-backdrop"></div>
<div class="admin-layout">
    <aside class="admin-sidebar" id="admin-sidebar">
HTML;
    echo render_nav($activeNav);
    echo '</aside><main class="admin-content">';
    echo $flashHtml;
}

function page_footer(): void
{
    echo '</main></div>';
    echo '</body></html>';
}
