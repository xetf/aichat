<?php
/**
 * @file bootstrap.php
 * @brief API 统一入口初始化文件 - 所有 API 入口必须首先加载此文件
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 职责：
 * 1. 初始化配置管理器（AppConfig）
 * 2. 设置错误和异常处理
 * 3. 配置 PHP 运行时参数
 * 4. 确保必要目录存在
 */

// 防止重复加载
defined('APP_BOOTSTRAPPED') && exit;
define('APP_BOOTSTRAPPED', true);

// ============================================
// 路径常量定义
// ============================================

/** @var string API 目录绝对路径 */
define('API_DIR', __DIR__);

/** @var string 代码根目录。本地开发时是项目根；安全部署时是 public 目录 */
define('PROJECT_ROOT', dirname(API_DIR));

// ============================================
// 加载配置类
// ============================================

require_once API_DIR . '/classes/AppConfig.php';

/** @var string 应用根目录。安全部署时是 public 的上一级 */
define('APP_ROOT', AppConfig::detectAppRoot(PROJECT_ROOT));

// Composer 自动加载（PhpOffice 等依赖）；未安装时不强求，业务代码按需检测
$composerAutoload = APP_ROOT . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}

// 初始化配置（从应用根目录读取 .env）
AppConfig::init(APP_ROOT);

/** @var string 私有数据根目录，不应放在 Web root 内 */
define('APP_PRIVATE_ROOT', AppConfig::path('PRIVATE_ROOT', APP_ROOT . '/private'));

// ============================================
// 加载日志工具类
// ============================================

require_once API_DIR . '/classes/AppLogger.php';

// 初始化日志路径
AppLogger::init();

// ============================================
// PHP 运行时配置
// ============================================

/**
 * 错误显示控制
 *
 * - 生产环境：关闭错误显示，写入日志
 * - 开发/测试环境：可显示错误，但仍记录日志
 */
if (AppConfig::isProduction()) {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
} else {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
}

/**
 * 字符集与时区设置
 * 注意：mb_internal_encoding 需要 mbstring 扩展，做兼容性保护
 */
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}
date_default_timezone_set('Asia/Shanghai');

/**
 * 返回上海时区的当前时间字符串，统一替代 SQLite CURRENT_TIMESTAMP
 * @return string Y-m-d H:i:s 格式
 */
function app_now(): string {
    return date('Y-m-d H:i:s');
}

/**
 * 返回上海时区的当前日期字符串
 * @return string Y-m-d 格式
 */
function app_today(): string {
    return date('Y-m-d');
}

// ============================================
// 全局异常处理器
// ============================================

// 加载 Response 类（异常处理器需要用到）
require_once API_DIR . '/classes/Response.php';

set_exception_handler(function (Throwable $exception) {
    // 记录异常日志
    if (function_exists('AppLogger::error')) {
        AppLogger::error('UNHANDLED_EXCEPTION', [
            'message' => $exception->getMessage(),
            'file'    => $exception->getFile(),
            'line'    => $exception->getLine(),
            'trace'   => $exception->getTraceAsString()
        ]);
    }

    // 如果 Response 类已加载，使用统一格式输出
    if (class_exists('Response')) {
        $detail = AppConfig::isDebug() ? $exception->getMessage() . " in {$exception->getFile()}:{$exception->getLine()}" : null;
        Response::error('SERVER_ERROR', '服务器发生未预期错误', 500, $detail);
    } else {
        // 兜底：直接输出 JSON
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'data'    => null,
            'message' => '服务器发生未预期错误',
            'error'   => [
                'code'   => 'SERVER_ERROR',
                'detail' => AppConfig::isDebug() ? $exception->getMessage() : null
            ],
            'meta'    => []
        ], JSON_UNESCAPED_UNICODE);
    }
});

// ============================================
// 确保必要目录存在
// ============================================

$requiredDirs = [
    APP_PRIVATE_ROOT . '/storage/logs',
];

foreach ($requiredDirs as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
}
