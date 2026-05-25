<?php
/**
 * @file register.php
 * @brief Auth API：用户注册
 * @method POST
 *
 * 请求体（JSON）：
 * {
 *   "username": "demo",
 *   "email": "demo@example.com",    // 可选
 *   "password": "password123",
 *   "client_id": "mksx_xxx"         // 可选，注册成功后触发匿名迁移
 * }
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

// 仅允许 POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST 请求', 405);
    exit;
}

require_once __DIR__ . '/../classes/AuthService.php';
require_once __DIR__ . '/../classes/SessionManager.php';

// 解析 JSON 请求体
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

if (!is_array($input)) {
    Response::error('INVALID_REQUEST', '请求体必须是有效的 JSON 格式', 400);
    exit;
}

$username = $input['username'] ?? '';
$email = $input['email'] ?? null;
$password = $input['password'] ?? '';
$clientId = trim($input['client_id'] ?? '');

try {
    // 调用 AuthService 注册
    $result = AuthService::register($username, $email, $password);

    if (!$result['success']) {
        Response::error($result['code'], $result['message'], 400);
        exit;
    }

    // 注册成功 → 自动登录
    SessionManager::start();
    $user = AuthService::getUserById($result['user_id']);

    if ($user) {
        SessionManager::login($user['id'], $user['username'], $user['role']);
    }

    // 如果提供了 client_id，标记需要迁移（实际迁移由前端或 login 流程处理）
    $migrationHint = '';
    if ($clientId !== '') {
        $migrationHint = ', 匿名数据待迁移';
    }

    Response::success([
        'user_id'   => $result['user_id'],
        'username'  => $username,
        'migrate'   => ($clientId !== ''),
    ], '注册成功' . $migrationHint);

} catch (Exception $e) {
    AppLogger::error('REGISTER_EXCEPTION', [
        'message' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ]);
    Response::error('SERVER_ERROR', '注册失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
