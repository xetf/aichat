<?php
/**
 * @file login.php
 * @brief Auth API：用户登录
 * @method POST
 *
 * 请求体（JSON）：
 * {
 *   "username_or_email": "demo",
 *   "password": "password123",
 *   "client_id": "mksx_xxx"         // 可选，触发匿名数据迁移
 * }
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST 请求', 405);
    exit;
}

require_once __DIR__ . '/../classes/AuthService.php';
require_once __DIR__ . '/../classes/SessionManager.php';

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

if (!is_array($input)) {
    Response::error('INVALID_REQUEST', '请求体必须是有效的 JSON 格式', 400);
    exit;
}

$identifier = trim($input['username_or_email'] ?? '');
$password = $input['password'] ?? '';
$clientId = trim($input['client_id'] ?? '');

try {
    // 调用 AuthService 认证
    $result = AuthService::authenticate($identifier, $password);

    if (!$result['success']) {
        Response::error($result['code'], $result['message'], 401);
        exit;
    }

    $user = $result['user'];

    // 写入 Session
    SessionManager::start();
    SessionManager::login($user['id'], $user['username'], $user['role']);

    // 返回用户信息 + CSRF Token + 跳转地址
    Response::success([
        'id'           => $user['id'],
        'username'     => $user['username'],
        'display_name' => $user['display_name'],
        'role'         => $user['role'],
        'csrf_token'   => SessionManager::getCsrfToken(),
        'redirect'     => '/index.php',
    ], '登录成功');

} catch (Exception $e) {
    AppLogger::error('LOGIN_EXCEPTION', [
        'message' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ]);
    Response::error('SERVER_ERROR', '登录失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
