<?php
/**
 * @file user_update.php
 * @brief Admin API：更新用户（改角色/禁用/重置密码）
 * @method POST /api/admin/user_update.php
 *
 * POST Body (JSON)：
 * {
 *   "user_id": 5,
 *   "action": "disable" | "enable" | "change_role" | "reset_password" | "update_profile",
 *   "role": "content_admin",          // change_role 时必填
 *   "new_password": "newpass123",     // reset_password 时必填
 *   "username": "...",                // update_profile 时用
 *   "display_name": "...",            // update_profile 时用
 *   "email": "..."                    // update_profile 时用
 * }
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/AuthService.php';
require_once __DIR__ . '/../classes/SessionManager.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST 请求', 405);
    exit;
}

// 必须是管理员
Permission::requireRole(['content_admin', 'super_admin']);

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

if (!is_array($input)) {
    Response::error('INVALID_REQUEST', '请求体必须是有效的 JSON 格式', 400);
    exit;
}

$targetUserId = (int)($input['user_id'] ?? 0);
$action = trim($input['action'] ?? '');
$currentUserId = SessionManager::getUserId();
$currentUserRole = SessionManager::getRole();

if ($targetUserId <= 0) {
    Response::error('VALIDATION_FAILED', 'user_id 不能为空', 400);
    exit;
}

// 禁止操作自己
if ($targetUserId === $currentUserId) {
    Response::error('VALIDATION_FAILED', '不能修改自己的账号状态', 400);
    exit;
}

$pdo = Database::getInstance()->getPDO();

// 检查目标用户存在
$stmt = $pdo->prepare("SELECT id, role, status, username, display_name, email FROM users WHERE id = :id");
$stmt->execute([':id' => $targetUserId]);
$targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$targetUser) {
    Response::error('NOT_FOUND', '用户不存在', 404);
    exit;
}

// 非超级管理员不能操作 super_admin
if ($currentUserRole !== 'super_admin' && $targetUser['role'] === 'super_admin') {
    Response::error('PERMISSION_DENIED', '无权操作超级管理员', 403);
    exit;
}

try {
    switch ($action) {
        case 'disable':
            if ($targetUser['status'] === 'disabled') {
                Response::error('INVALID_STATE', '该用户已被禁用', 400);
                exit;
            }
            $pdo->prepare("UPDATE users SET status='disabled', updated_at=:now WHERE id=:id")
               ->execute([':id' => $targetUserId, ':now' => app_now()]);
            AppLogger::info('ADMIN_USER_DISABLED', ['operator' => $currentUserId, 'target' => $targetUserId]);
            Response::success(null, '用户已禁用');
            break;

        case 'enable':
            if ($targetUser['status'] === 'active') {
                Response::error('INVALID_STATE', '该用户状态正常', 400);
                exit;
            }
            $pdo->prepare("UPDATE users SET status='active', updated_at=:now WHERE id=:id")
               ->execute([':id' => $targetUserId, ':now' => app_now()]);
            AppLogger::info('ADMIN_USER_ENABLED', ['operator' => $currentUserId, 'target' => $targetUserId]);
            Response::success(null, '用户已启用');
            break;

        case 'change_role':
            $newRole = trim($input['role'] ?? '');
            $validRoles = ['user', 'content_admin'];
            if ($currentUserRole === 'super_admin') {
                $validRoles[] = 'super_admin';
            }
            if (!in_array($newRole, $validRoles)) {
                Response::error('VALIDATION_FAILED', '无效的角色或无权设置该角色', 400);
                exit;
            }
            $pdo->prepare("UPDATE users SET role=:role, updated_at=:now WHERE id=:id")
               ->execute([':role' => $newRole, ':id' => $targetUserId, ':now' => app_now()]);
            AppLogger::info('ADMIN_USER_ROLE_CHANGED', [
                'operator' => $currentUserId, 'target' => $targetUserId,
                'old_role' => $targetUser['role'], 'new_role' => $newRole
            ]);
            Response::success(null, "角色已更改为 {$newRole}");
            break;

        case 'reset_password':
            $newPassword = trim($input['new_password'] ?? '');
            if (strlen($newPassword) < 8) {
                Response::error('VALIDATION_FAILED', '新密码至少需要 8 个字符', 400);
                exit;
            }
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password_hash=:hash, updated_at=:now WHERE id=:id")
               ->execute([':hash' => $hash, ':id' => $targetUserId, ':now' => app_now()]);
            AppLogger::info('ADMIN_USER_PASSWORD_RESET', ['operator' => $currentUserId, 'target' => $targetUserId]);
            Response::success(null, '密码已重置');
            break;

        case 'update_profile':
            $upd = [];
            $prm = [':id' => $targetUserId];

            $newUsername = trim($input['username'] ?? '');
            if ($newUsername !== '' && $newUsername !== ($targetUser['username'] ?? '')) {
                if (strlen($newUsername) < 2 || strlen($newUsername) > 30) {
                    Response::error('VALIDATION_FAILED', '用户名 2-30 个字符', 400); exit;
                }
                $chk = $pdo->prepare("SELECT id FROM users WHERE username = :u AND id != :id");
                $chk->execute([':u' => $newUsername, ':id' => $targetUserId]);
                if ($chk->fetch()) { Response::error('DUPLICATE', '用户名已被使用', 409); exit; }
                $upd[] = 'username = :un';
                $prm[':un'] = $newUsername;
            }

            $newDisplay = trim($input['display_name'] ?? '');
            if ($newDisplay !== '' && $newDisplay !== ($targetUser['display_name'] ?? '')) {
                if (strlen($newDisplay) > 30) { Response::error('VALIDATION_FAILED', '昵称不超过 30 个字符', 400); exit; }
                $upd[] = 'display_name = :dn';
                $prm[':dn'] = $newDisplay;
            }

            // 仅当客户端明确发送了 email 键时才处理
            if (array_key_exists('email', $input)) {
                $newEmail = trim($input['email']);
                $oldEmail = $targetUser['email'] ?? null;
                if ($newEmail !== $oldEmail) {
                    if ($newEmail !== '') {
                    if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                        Response::error('VALIDATION_FAILED', '邮箱格式不正确', 400); exit;
                    }
                    $chk = $pdo->prepare("SELECT id FROM users WHERE email = :e AND id != :id");
                    $chk->execute([':e' => $newEmail, ':id' => $targetUserId]);
                    if ($chk->fetch()) { Response::error('DUPLICATE', '邮箱已被使用', 409); exit; }
                }
                $upd[] = 'email = :em';
                $prm[':em'] = $newEmail === '' ? null : $newEmail;
                }
            }

            if (empty($upd)) {
                Response::error('VALIDATION_FAILED', '没有需要修改的字段', 400); exit;
            }
            $upd[] = 'updated_at = :now';
            $prm[':now'] = app_now();
            $pdo->prepare("UPDATE users SET " . implode(', ', $upd) . " WHERE id = :id")->execute($prm);
            AppLogger::info('ADMIN_USER_PROFILE_UPDATED', ['operator' => $currentUserId, 'target' => $targetUserId, 'fields' => array_keys($prm)]);
            Response::success(null, '用户资料已更新');
            break;

        default:
            Response::error('INVALID_ACTION', "不支持的操作: {$action}", 400);
    }
} catch (Exception $e) {
    AppLogger::error('ADMIN_USER_UPDATE_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '更新失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
