<?php
/**
 * @file Permission.php
 * @brief 权限中间层 - 提供统一的登录和角色权限校验方法
 *
 * 所有需要鉴权的 API 入口文件头部调用：
 *   Permission::requireLogin();                          // 必须登录
 *   Permission::requireRole(['content_admin']);         // 必须是指定角色之一
 *   Permission::requireSuperAdmin();                    // 必须是超级管理员
 *
 * 校验失败时自动输出 JSON 错误响应并终止脚本。
 *
 * v2.0.0: requireLogin / requireRole 改为从数据库实时验证状态和角色，
 *         确保管理员封禁/改角色后立即生效。
 */

require_once __DIR__ . '/SessionManager.php';

class Permission {
    private const ROLE_HIERARCHY = [
        'super_admin' => 3,
        'content_admin' => 2,
        'user' => 1,
    ];

    /** @var array|null 当前请求内缓存 */
    private static $currentUserRow = null;
    private static $dbLoaded = false;

    /**
     * 从 DB 加载当前用户行（请求级缓存，一次请求只查一次）
     */
    private static function loadUserRow(): void {
        if (self::$dbLoaded) return;
        self::$dbLoaded = true;

        $userId = SessionManager::getUserId();
        if ($userId === null) { self::$currentUserRow = null; return; }

        require_once __DIR__ . '/Database.php';
        $pdo = Database::getInstance()->getPDO();
        $stmt = $pdo->prepare("SELECT id, role, status FROM users WHERE id = :id");
        $stmt->execute([':id' => $userId]);
        self::$currentUserRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * 要求用户已登录且状态正常
     */
    public static function requireLogin(): void {
        SessionManager::start();

        if (!SessionManager::isLoggedIn()) {
            Response::error('PERMISSION_DENIED', '请先登录', 401);
            exit;
        }

        self::loadUserRow();

        if (self::$currentUserRow === null) {
            SessionManager::logout();
            Response::error('PERMISSION_DENIED', '用户不存在，请重新登录', 401);
            exit;
        }

        if ((self::$currentUserRow['status'] ?? '') !== 'active') {
            SessionManager::logout();
            Response::error('PERMISSION_DENIED', '账户已被禁用', 401);
            exit;
        }
    }

    /**
     * 要求用户具备指定角色之一
     */
    public static function requireRole(array $allowedRoles): void {
        self::requireLogin();

        // CSRF 防护：非安全方法必须验证 token
        self::requireCsrf();

        $role = self::$currentUserRow['role'] ?? null;

        if ($role === null || !in_array($role, $allowedRoles)) {
            AppLogger::warning('PERMISSION_ROLE_DENIED', [
                'user_id'        => SessionManager::getUserId(),
                'current_role'   => $role,
                'required_roles' => $allowedRoles,
            ]);
            Response::error('PERMISSION_DENIED', '权限不足', 403);
            exit;
        }
    }

    /**
     * 对非安全 HTTP 方法验证 CSRF Token
     *
     * Token 来源优先级：X-CSRF-Token 请求头 > JSON body 中的 csrf_token > POST 表单字段
     */
    private static function requireCsrf(): void {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }

        // 1. X-CSRF-Token 请求头（admin.js 发送方式）
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;

        // 2. JSON body 中的 csrf_token 字段
        if ($token === null) {
            $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
            if (stripos($contentType, 'application/json') !== false) {
                $raw = file_get_contents('php://input');
                if ($raw !== false && $raw !== '') {
                    $body = json_decode($raw, true);
                    if (is_array($body)) {
                        $token = $body['csrf_token'] ?? $body['_csrf_token'] ?? null;
                    }
                }
            }
        }

        // 3. 传统 POST 表单字段
        if ($token === null) {
            $token = $_POST['_csrf_token'] ?? null;
        }

        if (!SessionManager::validateCsrf($token)) {
            AppLogger::warning('CSRF_VALIDATION_FAILED', [
                'user_id' => SessionManager::getUserId(),
                'method'  => $method,
                'uri'     => $_SERVER['REQUEST_URI'] ?? '',
            ]);
            Response::error('CSRF_FAILED', '安全验证失败，请刷新页面后重试', 403);
            exit;
        }
    }

    /**
     * 要求是超级管理员
     */
    public static function requireSuperAdmin(): void {
        self::requireRole(['super_admin']);
    }

    /**
     * 判断用户是否具有指定角色（不中断执行，读 DB）
     */
    public static function hasRole(string $role): bool {
        SessionManager::start();
        self::loadUserRow();
        return (self::$currentUserRow['role'] ?? null) === $role;
    }

    /**
     * 判断当前角色是否 >= 目标角色
     */
    public static function hasRoleLevel(string $targetRole): bool {
        SessionManager::start();
        self::loadUserRow();
        $currentRole = self::$currentUserRow['role'] ?? null;

        if ($currentRole === null || $targetRole === null) {
            return false;
        }

        $currentLevel = self::ROLE_HIERARCHY[$currentRole] ?? 0;
        $targetLevel = self::ROLE_HIERARCHY[$targetRole] ?? 0;

        return $currentLevel >= $targetLevel;
    }
}
