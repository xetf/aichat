<?php
/**
 * @file config.php
 * @brief 全局配置中心 - 通过 AppConfig 统一读取环境变量（不再硬编码密钥）
 *         v2.1.0: AI 提供商优先从 DB 读取，.env 作为 fallback
 * @author Marx-Nexus Team
 * @version 2.1.0
 */

// 防止重复加载
defined('APP_CONFIG_LOADED') || define('APP_CONFIG_LOADED', true);

// 确保 bootstrap 已加载
if (!defined('APP_BOOTSTRAPPED')) {
    require_once __DIR__ . '/bootstrap.php';
}

/**
 * 获取 API 基础 URL（优先 DB，fallback .env）
 */
function getApiBaseUrl(): string
{
    $provider = getActiveProvider();
    return $provider['base_url'] ?? AppConfig::get('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/chat/completions');
}

/**
 * 获取 API 密钥（优先 DB，fallback .env）
 */
function getApiKey(): string
{
    $provider = getActiveProvider();
    return $provider['api_key'] ?? AppConfig::get('DEEPSEEK_API_KEY', '');
}

/**
 * 获取模型名称（优先 DB，fallback .env）
 */
function getModelName(): string
{
    $provider = getActiveProvider();
    return $provider['model'] ?? AppConfig::get('DEEPSEEK_MODEL', 'deepseek-v4-flash');
}

/**
 * 获取思考模式配置（优先 DB extra_params，fallback .env）
 */
function getThinkingMode(): string
{
    $provider = getActiveProvider();
    if (isset($provider['extra_params']['thinking']['type'])) {
        return $provider['extra_params']['thinking']['type'];
    }
    return AppConfig::get('DEEPSEEK_THINKING', 'disabled');
}

/**
 * 获取当前活跃的 AI 提供商完整配置
 *
 * 优先从 ai_providers 表读取 is_default=1 AND is_active=1 的提供商，
 * 若 DB 不可用或无匹配记录，则从 .env 构造 fallback 配置。
 * 结果会被静态缓存，避免重复查询。
 *
 * @return array{base_url:string, api_key:string, model:string, extra_params:array, extra_headers:array}
 */
function getActiveProvider(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    // 尝试从 DB 读取
    try {
        if (class_exists('Database')) {
            $pdo = Database::getInstance()->getPDO();
            $stmt = $pdo->query("SELECT * FROM ai_providers WHERE is_default=1 AND is_active=1 LIMIT 1");
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $cached = [
                    'id'               => (int)$row['id'],
                    'provider_type'    => $row['provider_type'],
                    'base_url'         => $row['base_url'],
                    'api_key'          => $row['api_key'],
                    'model'            => $row['model'],
                    'extra_params'     => json_decode($row['extra_params'], true) ?: [],
                    'extra_headers'    => json_decode($row['extra_headers'], true) ?: [],
                    'reasoning_effort' => isset($row['reasoning_effort']) ? (string)$row['reasoning_effort'] : '',
                ];
                return $cached;
            }
        }
    } catch (Throwable $e) {
        // DB 不可用时静默降级到 .env
    }

    // Fallback: 从 .env 构造
    $thinking = AppConfig::get('DEEPSEEK_THINKING', 'disabled');
    $cached = [
        'id'               => 0,
        'provider_type'    => 'deepseek',
        'base_url'         => AppConfig::get('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/chat/completions'),
        'api_key'          => AppConfig::get('DEEPSEEK_API_KEY', ''),
        'model'            => AppConfig::get('DEEPSEEK_MODEL', 'deepseek-v4-flash'),
        'extra_params'     => ['thinking' => ['type' => $thinking]],
        'extra_headers'    => [],
        'reasoning_effort' => '',
    ];
    return $cached;
}

/**
 * 数据库文件绝对路径
 */
if (!defined('DB_PATH')) {
    define('DB_PATH', AppConfig::path('DB_PATH', APP_PRIVATE_ROOT . '/data/marx_nexus.db'));
}
