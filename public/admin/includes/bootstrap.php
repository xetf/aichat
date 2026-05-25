<?php
/**
 * @file admin/includes/bootstrap.php
 * @brief 后台统一入口 — 加载基础组件 + 登录检查 + 管理员角色校验
 *        所有后台页面第一行: require_once __DIR__ . '/../includes/bootstrap.php';
 */

define('ADMIN_ROOT', realpath(__DIR__ . '/../..'));

require_once ADMIN_ROOT . '/api/bootstrap.php';
require_once ADMIN_ROOT . '/api/classes/SessionManager.php';
require_once ADMIN_ROOT . '/api/classes/Permission.php';
require_once ADMIN_ROOT . '/api/classes/Database.php';

SessionManager::start();

if (!SessionManager::isLoggedIn()) {
    $loginUrl = '/admin/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? '/admin/');
    header('Location: ' . $loginUrl);
    exit;
}

$role = SessionManager::getRole();
if (!in_array($role, ['content_admin', 'super_admin'])) {
    http_response_code(403);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>403 Forbidden</title></head>';
    echo '<body style="font-family:sans-serif;display:flex;justify-content:center;align-items:center;height:100vh;margin:0;background:#f5f5f5;">';
    echo '<div style="text-align:center;"><h1 style="font-size:72px;margin:0;color:#e0e0e0;">403</h1>';
    echo '<p style="color:#666;">你没有权限访问后台管理系统</p>';
    echo '<a href="/" style="color:#5b21b6;">返回首页</a></div></body></html>';
    exit;
}

define('ADMIN_USER_ID', SessionManager::getUserId());
define('ADMIN_USERNAME', SessionManager::getUsername());
define('ADMIN_ROLE', $role);
define('ADMIN_IS_SUPER', $role === 'super_admin');
