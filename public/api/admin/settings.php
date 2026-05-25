<?php
/**
 * @file settings.php
 * @brief Admin API：系统配置管理（读取 + 更新）
 * @method GET  /api/admin/settings.php          - 获取所有配置
 * @method PUT /api/admin/settings.php (or POST)  - 批量更新配置
 *
 * POST Body (JSON)：
 * {
 *   "settings": [
 *     { "key": "auth.registration_enabled", "value": "false" },
 *     { "key": "ai.guest_usage_enabled", "value": "true" }
 *   ]
 * }
 *
 * 或单个更新：
 *   { "key": "auth.registration_enabled", "value": "false" }
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/AuthService.php';

// 必须是超级管理员才能修改系统配置
Permission::requireSuperAdmin();
$pdo = Database::getInstance()->getPDO();

// 兜底：确保 system_settings 表存在并插入缺失默认行
_ensureSystemSettings($pdo);

/**
 * 自动创建 system_settings 表并补全所有默认配置项
 * 即使从未执行迁移文件也能正常使用
 */
function _ensureSystemSettings(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS system_settings (
            setting_key   TEXT    NOT NULL UNIQUE,
            setting_value TEXT    NOT NULL DEFAULT '',
            value_type    TEXT    NOT NULL DEFAULT 'string',
            updated_by    INTEGER,
            updated_at    TEXT
        )
    ");

    $defaults = [
        ['auth.registration_enabled',         'true',  'boolean'],
        ['ai.realtime_generation_enabled',     'true',  'boolean'],
        ['ai.guest_usage_enabled',             'false', 'boolean'],
        ['ai.daily_user_limit',                '50',    'integer'],
        ['content.auto_publish_ai_generated',  'true',  'boolean'],
        ['content.show_all_concepts',          'true',  'boolean'],
        ['content.graph_show_all',             'false', 'boolean'],
        ['site.maintenance_mode',              'false', 'boolean'],
    ];

    $insert = $pdo->prepare("
        INSERT OR IGNORE INTO system_settings (setting_key, setting_value, value_type)
        VALUES (:k, :v, :t)
    ");
    foreach ($defaults as [$k, $v, $t]) {
        $insert->execute([':k' => $k, ':v' => $v, ':t' => $t]);
    }
}

// ==================== GET：获取全部配置 ====================
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $pdo->query("
            SELECT setting_key, setting_value, value_type, updated_at
            FROM system_settings ORDER BY setting_key
        ");
        $settings = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 转换布尔值为可读形式
        foreach ($settings as &$row) {
            if ($row['value_type'] === 'boolean') {
                $row['display_value'] = in_array(strtolower($row['setting_value']), ['1', 'true', 'yes'])
                    ? true : false;
            } else {
                $row['display_value'] = $row['setting_value'];
            }
        }

        Response::success(['settings' => $settings]);

    } catch (Exception $e) {
        AppLogger::error('ADMIN_SETTINGS_READ_ERROR', ['message' => $e->getMessage()]);
        Response::error('SERVER_ERROR', '获取配置失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
    }
}

// ==================== POST / PUT：更新配置 ====================
elseif (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT'])) {
    try {
        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput, true);

        if (!is_array($input)) {
            Response::error('INVALID_REQUEST', '请求体必须是有效的 JSON 格式', 400);
            exit;
        }

        // 允许的配置键白名单（安全防护，防止注入任意键）
        $allowedKeys = [
            'auth.registration_enabled',
            'ai.realtime_generation_enabled',
            'ai.guest_usage_enabled',
            'ai.daily_user_limit',
            'content.auto_publish_ai_generated',
            'content.show_all_concepts',
            'content.graph_show_all',
            'site.maintenance_mode',
        ];

        // 支持两种格式：批量数组或单条对象
        $updates = [];
        if (isset($input['settings']) && is_array($input['settings'])) {
            // 批量格式: {"settings": [{"key":"...", "value":"..."}]}
            $updates = $input['settings'];
        } elseif (isset($input['key']) && isset($input['value'])) {
            // 单条格式: {"key":"...", "value":"..."}
            $updates = [$input];
        } else {
            Response::error('INVALID_REQUEST', '缺少 settings 数组或 key/value 字段', 400);
            exit;
        }

        $updatedCount = 0;

        // 用 upsert 替代 UPDATE：新增的配置键（如迁移未跑）也能正常写入
        $upsert = $pdo->prepare("
            INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at)
            VALUES (:k, :v, :op, :nw)
            ON CONFLICT(setting_key) DO UPDATE SET
                setting_value = :v2,
                updated_by = :op2,
                updated_at = :nw2
        ");

        $currentUserId = SessionManager::getUserId();
        $now = app_now();

        foreach ($updates as $item) {
            $key = trim($item['key'] ?? '');
            $value = $item['value'] !== null ? (string)$item['value'] : '';

            // 白名单校验
            if (!in_array($key, $allowedKeys)) {
                continue; // 静默跳过不合法的键
            }

            $upsert->execute([
                ':k'   => $key,
                ':v'   => $value,
                ':op'  => $currentUserId,
                ':nw'  => $now,
                ':v2'  => $value,
                ':op2' => $currentUserId,
                ':nw2' => $now,
            ]);
            $updatedCount++;
        }

        AppLogger::info('ADMIN_SETTINGS_UPDATED', [
            'operator' => $currentUserId,
            'count'    => $updatedCount,
        ]);

        Response::success([
            'updated' => $updatedCount,
        ], "已更新 {$updatedCount} 项配置");

    } catch (Exception $e) {
        AppLogger::error('ADMIN_SETTINGS_UPDATE_ERROR', ['message' => $e->getMessage()]);
        Response::error('SERVER_ERROR', '更新配置失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
    }
} else {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET / POST / PUT', 405);
}
