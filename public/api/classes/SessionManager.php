<?php
/**
 * @file SessionManager.php
 * @brief PHP Session 管理器 - 统一管理会话生命周期和安全配置
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 职责：
 * 1. 启动 Session 并配置安全参数（HttpOnly, SameSite 等）
 * 2. 提供登录/登出/状态检查的统一接口
 * 3. 存储/读取当前登录用户 ID
 *
 * 使用方式：
 * SessionManager::start();
 * $userId = SessionManager::getUserId();
 */

class SessionManager {
    /** @var string Session 中存储用户 ID 的键名 */
    private const USER_KEY = 'user_id';

    /** @var string Session 中存储 CSRF Token 的键名 */
    private const CSRF_KEY = 'csrf_token';

    /** @var bool Session 是否已初始化 */
    private static bool $started = false;

    /**
     * 启动并配置 Session
     * 多次调用安全幂等，不会重复启动
     */
    public static function start(): void {
        if (self::$started) {
            return;
        }

        // Session 名称（避免默认的 PHPSESSID 暴露技术栈）
        $sessionName = AppConfig::get('AUTH_SESSION_NAME', 'mksx_session');
        session_name($sessionName);

        // 自定义 Session 存储路径（便于迁移和备份）
        $savePath = AppConfig::get('SESSION_SAVE_PATH', '');
        if ($savePath !== '') {
            // 解析 {APP_ROOT} / {PRIVATE_ROOT} 占位符
            $savePath = AppConfig::resolvePath($savePath);
            if (!is_dir($savePath)) {
                mkdir($savePath, 0775, true);
            }
            if (is_writable($savePath)) {
                session_save_path($savePath);
            }
        }

        // 安全参数配置
        $lifetime = (int) AppConfig::int('SESSION_LIFETIME', 86400); // 默认24小时

        // Cookie 安全设置
        $secureCookie = AppConfig::isProduction(); // 生产环境启用 Secure
        $params = [
            'lifetime' => $lifetime,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $secureCookie,
            'httponly' => true,
            'samesite' => 'Lax',  // Lax 允许顶级导航 POST，Strict 则连表单提交都拦截
        ];

        // PHP 7.3+ 支持 session_set_cookie_params 数组形式
        if (PHP_VERSION_ID >= 70300) {
            session_set_cookie_params($params);
        } else {
            // 兼容旧版 PHP
            session_set_cookie_params(
                $params['lifetime'],
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_start();
        self::$started = true;

        // 首次访问时生成 CSRF Token
        if (!isset($_SESSION[self::CSRF_KEY])) {
            $_SESSION[self::CSRF_KEY] = bin2hex(random_bytes(32));
        }
    }

    /**
     * 用户登录成功后调用 - 将用户信息写入 Session
     *
     * @param int    $userId   用户 ID
     * @param string $username 用户名（日志用）
     * @param string $role     用户角色
     */
    public static function login(int $userId, string $username, string $role): void {
        self::ensureStarted();

        // 登录时强制更换会话 ID，防止会话固定攻击。
        // true = 删除旧会话文件，避免残留数据被下一个拿到同一 cookie 的人复用。
        session_regenerate_id(true);

        $_SESSION[self::USER_KEY] = $userId;
        $_SESSION['username'] = $username;
        $_SESSION['role'] = $role;

        AppLogger::info('USER_LOGIN', [
            'user_id' => $userId,
            'username' => $username,
            'role' => $role,
        ]);
    }

    /**
     * 用户退出登录
     */
    public static function logout(): void {
        self::ensureStarted();

        $userId = $_SESSION[self::USER_KEY] ?? null;
        $username = $_SESSION['username'] ?? null;

        // 清空 Session 数据
        $_SESSION = [];

        // 删除 Cookie 中的 Session ID
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        // 销毁 Session 文件
        session_destroy();

        AppLogger::info('USER_LOGOUT', [
            'user_id' => $userId,
            'username' => $username,
        ]);

        self::$started = false;
    }

    /**
     * 获取当前登录用户的 ID，未登录返回 null
     *
     * @return int|null 用户 ID 或 null
     */
    public static function getUserId(): ?int {
        self::ensureStarted();
        return $_SESSION[self::USER_KEY] ?? null;
    }

    /**
     * 获取当前登录用户的角色，未登录返回 null
     *
     * @return string|null 角色名或 null
     */
    public static function getRole(): ?string {
        self::ensureStarted();
        return $_SESSION['role'] ?? null;
    }

    /**
     * 获取当前登录用户的用户名，未登录返回 null
     *
     * @return string|null 用户名或 null
     */
    public static function getUsername(): ?string {
        self::ensureStarted();
        return $_SESSION['username'] ?? null;
    }

    /**
     * 判断是否有用户登录
     *
     * @return bool 已登录返回 true
     */
    public static function isLoggedIn(): bool {
        return self::getUserId() !== null;
    }

    /**
     * 获取当前登录用户的完整信息（从 Session 读取）
     * 未登录时返回 null
     *
     * @return array|null 用户信息数组或 null
     */
    public static function getCurrentUser(): ?array {
        $userId = self::getUserId();
        if ($userId === null) {
            return null;
        }
        return [
            'id'       => $userId,
            'username' => $_SESSION['username'] ?? null,
            'role'     => $_SESSION['role'] ?? null,
        ];
    }

    /**
     * 获取当前 CSRF Token
     *
     * @return string 32字节十六进制 token
     */
    public static function getCsrfToken(): string {
        self::ensureStarted();
        return $_SESSION[self::CSRF_KEY];
    }

    /**
     * 验证 CSRF Token 是否匹配
     *
     * @param string|null $token 客户端提交的 token
     * @return bool 匹配返回 true
     */
    public static function validateCsrf(?string $token): bool {
        if ($token === null) {
            return false;
        }
        return hash_equals(self::getCsrfToken(), $token);
    }

    /**
     * 确保 Session 已启动（内部保护方法）
     */
    private static function ensureStarted(): void {
        if (!self::$started) {
            self::start();
        }
    }
}
