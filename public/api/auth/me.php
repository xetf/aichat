<?php
/**
 * @file me.php
 * @brief Auth API：获取当前登录用户信息
 * @method GET
 *
 * 响应：
 * - 已登录: { user: { id, username, display_name, role } }
 * - 未登录: { user: null }
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET 请求', 405);
    exit;
}

require_once __DIR__ . '/../classes/SessionManager.php';
require_once __DIR__ . '/../classes/AuthService.php';

try {
    SessionManager::start();
    $userId = SessionManager::getUserId();

    if ($userId === null) {
        // 未登录 - 返回空但 success=true，前端据此判断显示状态
        Response::success([
            'user' => null,
        ]);
        exit;
    }

    $user = AuthService::getUserById($userId, true);

    if ($user === null || ($user['status'] ?? '') !== 'active') {
        // Session 有 ID 但用户不存在或已被禁用 → 清理 session
        SessionManager::logout();
        if ($user !== null) {
            // 用户存在但被禁用 → 返回 status 让前端踢出提示
            Response::success([
                'user' => [
                    'id'           => $user['id'],
                    'username'     => $user['username'],
                    'display_name' => $user['display_name'],
                    'role'         => $user['role'],
                    'status'       => $user['status'],
                ],
            ], '账户已被禁用');
            exit;
        }
        Response::success([
            'user' => null,
        ], '会话已失效，请重新登录');
        exit;
    }

    Response::success([
        'user' => [
            'id'           => $user['id'],
            'username'     => $user['username'],
            'display_name' => $user['display_name'],
            'role'         => $user['role'],
            'status'       => $user['status'],
        ],
        'csrf_token' => SessionManager::getCsrfToken(),
    ]);

} catch (Exception $e) {
    AppLogger::error('ME_EXCEPTION', [
        'message' => $e->getMessage(),
    ]);
    Response::error('SERVER_ERROR', '获取用户信息失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
