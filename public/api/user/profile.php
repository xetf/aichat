<?php
/**
 * @file profile.php
 * @brief 用户个人中心 API — 获取资料 / 修改昵称 / 修改密码
 * @method GET         获取当前用户完整资料
 * @method POST        修改昵称 (action=update_nickname) 或修改密码 (action=change_password)
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/SessionManager.php';
require_once __DIR__ . '/../classes/AuthService.php';

SessionManager::start();
$userId = SessionManager::getUserId();

if ($userId === null) {
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

$pdo = Database::getInstance()->getPDO();

// ==================== GET：获取当前用户资料 ====================
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = AuthService::getUserById($userId);
    if ($user === null) {
        Response::error('NOT_FOUND', '用户不存在', 404);
        exit;
    }
    Response::success(['user' => $user]);
    exit;
}

// ==================== POST：修改昵称或密码 ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $action = $input['action'] ?? '';

    if ($action === 'update_nickname') {
        $nickname = trim($input['display_name'] ?? '');
        if ($nickname === '') {
            Response::error('VALIDATION_FAILED', '昵称不能为空', 400);
            exit;
        }
        if (strlen($nickname) > 30) {
            Response::error('VALIDATION_FAILED', '昵称长度不能超过 30 个字符', 400);
            exit;
        }

        $pdo->prepare("UPDATE users SET display_name = :dn, updated_at = :now WHERE id = :id")
            ->execute([':dn' => $nickname, ':id' => $userId, ':now' => app_now()]);

        AppLogger::info('USER_NICKNAME_UPDATED', ['user_id' => $userId]);
        Response::success(['display_name' => $nickname], '昵称修改成功');
        exit;
    }

    if ($action === 'change_password') {
        $oldPassword = $input['old_password'] ?? '';
        $newPassword = $input['new_password'] ?? '';
        $confirmPassword = $input['confirm_password'] ?? '';

        if ($oldPassword === '' || $newPassword === '') {
            Response::error('VALIDATION_FAILED', '密码不能为空', 400);
            exit;
        }
        if (strlen($newPassword) < 8) {
            Response::error('VALIDATION_FAILED', '新密码至少需要 8 个字符', 400);
            exit;
        }
        if ($newPassword !== $confirmPassword) {
            Response::error('VALIDATION_FAILED', '两次输入的新密码不一致', 400);
            exit;
        }

        // 验证旧密码
        $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = :id");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || !password_verify($oldPassword, $row['password_hash'])) {
            Response::error('INVALID_CREDENTIALS', '旧密码错误', 403);
            exit;
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password_hash = :hash, updated_at = :now WHERE id = :id")
            ->execute([':hash' => $newHash, ':id' => $userId, ':now' => app_now()]);

        AppLogger::info('USER_PASSWORD_CHANGED', ['user_id' => $userId]);
        Response::success(null, '密码修改成功');
        exit;
    }

    Response::error('INVALID_ACTION', '不支持的操作: ' . $action, 400);
    exit;
}

Response::error('METHOD_NOT_ALLOWED', '仅支持 GET / POST', 405);
