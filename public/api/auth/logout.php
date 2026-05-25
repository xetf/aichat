<?php
/**
 * @file logout.php
 * @brief Auth API：退出登录
 * @method POST
 *
 * 请求：无参数（需携带 session cookie）
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST 请求', 405);
    exit;
}

require_once __DIR__ . '/../classes/SessionManager.php';

try {
    SessionManager::start();
    SessionManager::logout();

    Response::success(null, '已退出登录');
} catch (Exception $e) {
    // 退出操作即使异常也返回成功（session 已被清理）
    Response::success(null, '已退出登录');
}
