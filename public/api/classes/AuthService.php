<?php
/**
 * @file AuthService.php
 * @brief 用户认证服务 - 注册、登录、用户查询的核心业务逻辑
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 职责：
 * 1. 用户注册（含注册开关检查、字段校验）
 * 2. 用户登录（含密码验证、账号状态检查）
 * 3. 用户信息查询
 * 4. 密码处理
 *
 * 使用方式：
 * AuthService::register('demo', 'demo@mail.com', 'password123');
 * $user = AuthService::authenticate('demo', 'password123');
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AppLogger.php';

class AuthService {
    /** @var int 密码最小长度 */
    private const MIN_PASSWORD_LENGTH = 8;

    /**
     * 注册新用户
     *
     * @param string $username 用户名
     * @param string|null $email 邮箱（可选）
     * @param string $password 明文密码
     * @return array ['success'=>true, 'user_id'=>int] 或 ['success'=>false, 'error'=>'...']
     */
    public static function register(string $username, ?string $email, string $password): array {
        // 1. 检查注册开关
        if (!self::isRegistrationEnabled()) {
            return self::errorResult('REGISTRATION_DISABLED', '当前未开放注册');
        }

        // 2. 校验用户名
        $username = trim($username);
        if (empty($username)) {
            return self::errorResult('VALIDATION_FAILED', '用户名不能为空');
        }
        if (strlen($username) < 2 || strlen($username) > 30) {
            return self::errorResult('VALIDATION_FAILED', '用户名长度需在 2-30 个字符之间');
        }
        if (!preg_match('/^[a-zA-Z0-9_\x{4e00}-\x{9fa5}]+$/u', $username)) {
            return self::errorResult('VALIDATION_FAILED', '用户名只能包含字母、数字、下划线和中文');
        }

        // 3. 校验邮箱（如果提供了的话）
        if ($email !== null && $email !== '') {
            $email = trim($email);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return self::errorResult('VALIDATION_FAILED', '邮箱格式不正确');
            }
        } else {
            $email = null;
        }

        // 4. 校验密码强度
        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            return self::errorResult('VALIDATION_FAILED', '密码至少需要 ' . self::MIN_PASSWORD_LENGTH . ' 个字符');
        }

        // 5. 检查用户名/邮箱唯一性
        $db = Database::getInstance();
        $pdo = $db->getPDO();

        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = :username LIMIT 1");
        $stmt->execute(['username' => $username]);
        if ($stmt->fetch()) {
            return self::errorResult('DUPLICATE_USERNAME', '该用户名已被使用');
        }

        if ($email !== null) {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
            $stmt->execute(['email' => $email]);
            if ($stmt->fetch()) {
                return self::errorResult('DUPLICATE_EMAIL', '该邮箱已被注册');
            }
        }

        // 6. 创建用户
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $displayName = $username; // 默认显示名为用户名

        $stmt = $pdo->prepare("
            INSERT INTO users (username, email, password_hash, display_name, role, status)
            VALUES (:username, :email, :password_hash, :display_name, 'user', 'active')
        ");
        $stmt->execute([
            'username'     => $username,
            'email'        => $email,
            'password_hash' => $passwordHash,
            'display_name' => $displayName,
        ]);

        $userId = (int) $pdo->lastInsertId();

        AppLogger::info('USER_REGISTERED', [
            'user_id' => $userId,
            'username' => $username,
            'has_email' => $email !== null,
        ]);

        return [
            'success' => true,
            'user_id'  => $userId,
        ];
    }

    /**
     * 用户认证（登录）
     *
     * @param string $identifier 用户名或邮箱
     * @param string $password 明文密码
     * @return array 成功: ['success'=>true, 'user'=>['id','username','display_name','role']]
     *              失败: ['success'=>false, 'code'=>'...', 'message'=>'...']
     */
    public static function authenticate(string $identifier, string $password): array {
        $identifier = trim($identifier);
        if (empty($identifier)) {
            return self::errorResult('VALIDATION_FAILED', '请输入用户名或邮箱');
        }
        if (empty($password)) {
            return self::errorResult('VALIDATION_FAILED', '请输入密码');
        }

        $user = self::findUserByIdentifier($identifier);

        if ($user === null) {
            AppLogger::warning('LOGIN_FAILED_NOT_FOUND', ['identifier' => $identifier]);
            return self::errorResult('INVALID_CREDENTIALS', '用户名或密码错误');
        }

        if ($user['status'] === 'disabled') {
            AppLogger::warning('LOGIN_USER_DISABLED', ['user_id' => $user['id']]);
            return self::errorResult('USER_DISABLED', '该账号已被禁用，请联系管理员');
        }

        if (!password_verify($password, $user['password_hash'])) {
            AppLogger::warning('LOGIN_WRONG_PASSWORD', ['user_id' => $user['id']]);
            return self::errorResult('INVALID_CREDENTIALS', '用户名或密码错误');
        }

        // 更新最后登录时间 + 心跳时间（登录即视为在线）
        $db = Database::getInstance();
        $stmt = $db->getPDO()->prepare(
            "UPDATE users SET last_login_at = :now, last_heartbeat_at = :now2 WHERE id = :id"
        );
        $stmt->execute(['id' => $user['id'], ':now' => app_now(), ':now2' => app_now()]);

        AppLogger::info('LOGIN_SUCCESS', [
            'user_id' => $user['id'],
            'username' => $user['username'],
        ]);

        // 返回安全信息（不包含 password_hash 等敏感字段）
        return [
            'success' => true,
            'user'    => [
                'id'           => $user['id'],
                'username'     => $user['username'],
                'display_name' => $user['display_name'] ?? $user['username'],
                'role'         => $user['role'],
                'status'       => $user['status'],
            ],
        ];
    }

    /**
     * 根据用户 ID 获取公开信息（不包含密码等敏感数据）
     *
     * @param int $userId 用户 ID
     * @return array|null 用户信息数组，不存在返回 null
     */
    public static function getUserById(int $userId, bool $allStatuses = false): ?array {
        $db = Database::getInstance();
        $sql = "SELECT id, username, email, display_name, role, status, created_at, last_login_at
                FROM users WHERE id = :id";
        if (!$allStatuses) {
            $sql .= " AND status = 'active'";
        }
        $stmt = $db->getPDO()->prepare($sql);
        $stmt->execute(['id' => $userId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * 检查注册是否开放
     *
     * @return bool 开放返回 true
     */
    public static function isRegistrationEnabled(): bool {
        return self::getSettingBool('auth.registration_enabled', true);
    }

    /**
     * 获取系统配置值（布尔类型）
     *
     * @param string      $key 配置键名
     * @param bool        $default 默认值
     * @return bool 配置值
     */
    public static function getSettingBool(string $key, bool $default): bool {
        try {
            $db = Database::getInstance();
            $stmt = $db->getPDO()->prepare(
                "SELECT setting_value FROM system_settings WHERE setting_key = :key"
            );
            $stmt->execute(['key' => $key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                return $default;
            }

            return in_array(strtolower($row['setting_value']), ['1', 'true', 'yes', 'on']);
        } catch (Exception $e) {
            AppLogger::warning('SETTING_READ_ERROR', ['key' => $key, 'error' => $e->getMessage()]);
            return $default;
        }
    }

    /**
     * 获取系统配置值（浮点类型）
     *
     * @param string $key     配置键名
     * @param float  $default 默认值（key 不存在 / 解析失败时返回）
     * @return float 配置值
     */
    public static function getSettingFloat(string $key, float $default): float {
        try {
            $db = Database::getInstance();
            $stmt = $db->getPDO()->prepare(
                "SELECT setting_value FROM system_settings WHERE setting_key = :key"
            );
            $stmt->execute(['key' => $key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row || !is_numeric($row['setting_value'])) return $default;
            return (float) $row['setting_value'];
        } catch (Exception $e) {
            AppLogger::warning('SETTING_READ_ERROR', ['key' => $key, 'error' => $e->getMessage()]);
            return $default;
        }
    }

    /**
     * 获取系统配置值（整数类型）
     */
    public static function getSettingInt(string $key, int $default): int {
        try {
            $db = Database::getInstance();
            $stmt = $db->getPDO()->prepare(
                "SELECT setting_value FROM system_settings WHERE setting_key = :key"
            );
            $stmt->execute(['key' => $key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) return $default;
            $v = (int) $row['setting_value'];
            return $v >= 0 ? $v : $default;
        } catch (Exception $e) {
            return $default;
        }
    }

    // ============================================================
    // 系统设置快捷方法
    // ============================================================

    /** 是否允许游客使用AI功能 */
    public static function isGuestUsageEnabled(): bool {
        return self::getSettingBool('ai.guest_usage_enabled', false);
    }

    /** 是否允许AI实时生成新概念 */
    public static function isRealtimeGenerationEnabled(): bool {
        return self::getSettingBool('ai.realtime_generation_enabled', true);
    }

    /** 每日AI操作次数上限 */
    public static function getDailyUserLimit(): int {
        return self::getSettingInt('ai.daily_user_limit', 50);
    }

    /**
     * 强制检查"每用户每日 AI 总调用上限"。超限直接 Response::error 终止请求。
     *
     * 设计语义（与后台设置项 ai.daily_user_limit 对齐）：
     *   - N > 0：该用户当天所有 type（concept_gen / deep_parse / qna / learning_path / relation_gen）
     *           调用合计的硬上限为 N
     *   - N <= 0：不限制
     *
     * 调用位置：各 AI 端点在"缓存命中之后、实际请求 LLM 之前"调用本方法。
     *
     * @param int|null $userId 当前用户 ID（null 表示匿名/系统调用，跳过限额）
     * @return void 超限时通过 Response::error 终止；未超限则继续
     */
    public static function enforceDailyUserLimit(?int $userId): void {
        if ($userId === null) {
            return;
        }
        $limit = self::getDailyUserLimit();
        if ($limit <= 0) {
            return;
        }

        try {
            $pdo = Database::getInstance()->getPDO();
            $stmt = $pdo->prepare(
                "SELECT COALESCE(SUM(call_count), 0) FROM ai_call_daily
                 WHERE stat_date = :today AND user_id = :uid"
            );
            $stmt->execute([':uid' => $userId, ':today' => app_today()]);
            $today = (int)$stmt->fetchColumn();
        } catch (Exception $e) {
            // 查询失败时静默放行：避免数据库瞬时故障让全站 AI 功能瘫痪
            AppLogger::warning('DAILY_LIMIT_QUERY_FAIL', ['error' => $e->getMessage()]);
            return;
        }

        if ($today >= $limit) {
            Response::error(
                'DAILY_LIMIT_EXCEEDED',
                "今日 AI 调用次数已达上限（{$today}/{$limit}），请明日再试"
            );
            // Response::error 内部已 exit
        }
    }

    /** AI生成的内容是否自动发布 */
    public static function isAutoPublishAIEnabled(): bool {
        return self::getSettingBool('content.auto_publish_ai_generated', false);
    }

    /** 是否开启维护模式 */
    public static function isMaintenanceMode(): bool {
        return self::getSettingBool('site.maintenance_mode', false);
    }

    // ============================================================
    // 私有辅助方法
    // ============================================================

    /**
     * 通过用户名或邮箱查找用户
     *
     * @param string $identifier 用户名或邮箱
     * @return array|null 用户完整行（含 password_hash），不存在返回 null
     */
    private static function findUserByIdentifier(string $identifier): ?array {
        $db = Database::getInstance();
        $stmt = $db->getPDO()->prepare("
            SELECT * FROM users
            WHERE (username = :identifier OR email = :identifier)
            LIMIT 1
        ");
        $stmt->execute(['identifier' => $identifier]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * 构造标准错误结果
     */
    private static function errorResult(string $code, string $message): array {
        return [
            'success' => false,
            'code'    => $code,
            'message' => $message,
        ];
    }
}
