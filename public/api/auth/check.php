<?php
/**
 * @file check.php
 * @brief Auth API：检查当前登录状态
 * @method GET
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/SessionManager.php';

SessionManager::start();
$userId = SessionManager::getUserId();

if ($userId !== null) {
    Response::success([
        'user' => [
            'id'       => $userId,
            'username' => SessionManager::getUsername() ?? '',
            'role'     => SessionManager::getRole() ?? 'user',
        ],
    ]);
} else {
    http_response_code(401);
    Response::error('NOT_LOGGED_IN', '未登录', 401);
}
