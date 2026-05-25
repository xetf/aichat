<?php
/**
 * @file users.php
 * @brief Admin API：用户管理（列表查询 + 创建用户）
 * @method GET  /api/admin/users.php          - 获取用户列表
 * @method POST /api/admin/users.php          - 创建新用户（管理员代创建，不受注册开关限制）
 *
 * GET 参数：
 *   ?page=1&limit=20&role=&status=&search=
 *
 * POST Body (JSON)：
 * {
 *   "username": "newuser",
 *   "email": "user@mail.com",
 *   "password": "xxx",
 *   "role": "user",
 *   "display_name": "昵称"
 * }
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/AuthService.php';
require_once __DIR__ . '/../classes/SessionManager.php';

// 所有 admin 接口必须登录且为管理员
Permission::requireRole(['content_admin', 'super_admin']);
$currentUserRole = SessionManager::getRole();
$pdo = Database::getInstance()->getPDO();

// ==================== GET：用户列表 ====================
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        // 筛选条件
        $id = $_GET['id'] ?? '';
        $role = $_GET['role'] ?? '';
        $status = $_GET['status'] ?? '';
        $search = trim($_GET['search'] ?? '');

        $where = ['1=1'];
        $params = [];

        if ($id !== '') {
            $where[] = 'u.id = :id';
            $params[':id'] = (int) $id;
        }
        if ($role !== '') {
            $where[] = 'u.role = :role';
            $params[':role'] = $role;
        }
        if ($status !== '') {
            $where[] = 'u.status = :status';
            $params[':status'] = $status;
        }
        if ($search !== '') {
            $where[] = '(u.username LIKE :search OR u.email LIKE :search OR u.display_name LIKE :search)';
            $params[':search'] = '%' . $search . '%';
        }

        // 普通内容管理员只能查看非 super_admin 用户
        if ($currentUserRole !== 'super_admin') {
            $where[] = "u.role != 'super_admin'";
        }

        $whereSql = implode(' AND ', $where);

        // 总数
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        // 分页数据（不返回 password_hash，在线状态由后端判定）
        $stmt = $pdo->prepare("
            SELECT id, username, email, display_name, role, status,
                   created_at, updated_at, last_login_at, last_heartbeat_at,
                   CASE WHEN last_heartbeat_at >= :twoMinAgo THEN 1 ELSE 0 END AS is_online
            FROM users u WHERE {$whereSql}
            ORDER BY id DESC LIMIT :limit OFFSET :offset
        ");
        $params[':limit'] = $limit;
        $params[':offset'] = $offset;
        $params[':twoMinAgo'] = date('Y-m-d H:i:s', time() - 120);
        $stmt->execute($params);
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $responseData = [
            'users' => $users,
            'total' => $total,
            'page'  => $page,
            'limit' => $limit,
        ];

        // 查询单个用户时，附加触发生成的词条列表
        if ($id !== '' && !empty($users)) {
            $discoveriesStmt = $pdo->prepare("
                SELECT cd.keyword, cd.discovered_at, cd.trigger_keyword
                FROM concept_discoveries cd
                WHERE cd.discoverer_id = :uid
                ORDER BY cd.discovered_at DESC LIMIT 50
            ");
            $discoveriesStmt->execute([':uid' => (int)$id]);
            $responseData['triggered_concepts'] = $discoveriesStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        Response::success($responseData);

    } catch (Exception $e) {
        AppLogger::error('ADMIN_USERS_LIST_ERROR', ['message' => $e->getMessage()]);
        Response::error('SERVER_ERROR', '获取用户列表失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
    }
}

// ==================== POST：创建用户（管理员代创建）====================
elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput, true);

        if (!is_array($input)) {
            Response::error('INVALID_REQUEST', '请求体必须是有效的 JSON 格式', 400);
            exit;
        }

        $username = trim($input['username'] ?? '');
        $email = isset($input['email']) && $input['email'] !== '' ? trim($input['email']) : null;
        $password = $input['password'] ?? '';
        $role = trim($input['role'] ?? 'user');
        $displayName = trim($input['display_name'] ?? '');

        // 校验必填字段
        if ($username === '' || $password === '') {
            Response::error('VALIDATION_FAILED', '用户名和密码不能为空', 400);
            exit;
        }

        // 角色合法性检查
        $validRoles = ['user', 'content_admin'];
        if ($currentUserRole === 'super_admin') {
            $validRoles[] = 'super_admin';
        }
        if (!in_array($role, $validRoles)) {
            Response::error('VALIDATION_FAILED', '无效的角色或无权创建该角色', 400);
            exit;
        }

        // 调用 AuthService 注册（跳过注册开关检查）
        // 这里直接操作数据库绕过开关，因为这是管理员行为
        if (strlen($password) < 8) {
            Response::error('VALIDATION_FAILED', '密码至少需要 8 个字符', 400);
            exit;
        }

        // 用户名唯一性
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = :username LIMIT 1");
        $checkStmt->execute([':username' => $username]);
        if ($checkStmt->fetch()) {
            Response::error('DUPLICATE_USERNAME', '该用户名已被使用', 409);
            exit;
        }

        if ($email !== null) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Response::error('VALIDATION_FAILED', '邮箱格式不正确', 400);
                exit;
            }
            $checkEmail = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
            $checkEmail->execute([':email' => $email]);
            if ($checkEmail->fetch()) {
                Response::error('DUPLICATE_EMAIL', '该邮箱已被注册', 409);
                exit;
            }
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $displayName = $displayName ?: $username;

        $insertStmt = $pdo->prepare("
            INSERT INTO users (username, email, password_hash, display_name, role, status)
            VALUES (:username, :email, :password_hash, :display_name, :role, 'active')
        ");
        $insertStmt->execute([
            ':username'     => $username,
            ':email'        => $email,
            ':password_hash' => $passwordHash,
            ':display_name' => $displayName,
            ':role'         => $role,
        ]);

        $userId = (int) $pdo->lastInsertId();

        AppLogger::info('ADMIN_USER_CREATED', [
            'operator_id' => SessionManager::getUserId(),
            'created_user_id' => $userId,
            'username' => $username,
            'role' => $role,
        ]);

        Response::success([
            'id'      => $userId,
            'username' => $username,
            'role'    => $role,
        ], '用户创建成功');

    } catch (Exception $e) {
        AppLogger::error('ADMIN_USER_CREATE_ERROR', ['message' => $e->getMessage()]);
        Response::error('SERVER_ERROR', '创建用户失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
    }
} else {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET / POST', 405);
}
