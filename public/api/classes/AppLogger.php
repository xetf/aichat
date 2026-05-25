<?php
/**
 * @file AppLogger.php
 * @brief 应用日志工具类 - 统一错误日志记录（JSON Lines 格式）
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 日志格式：
 * {"level":"error","time":"2026-04-25T10:00:00+08:00","path":"/api/qna.php","code":"LLM_REQUEST_FAILED","message":"..."}
 *
 * 使用方式：
 *   AppLogger::info('OPERATION', ['key' => 'value']);
 *   AppLogger::warning('DEPRECATION', ['detail' => '...']);
 *   AppLogger::error('CRASH', ['exception' => $e->getMessage()]);
 */

class AppLogger
{
    /** @var string 日志文件路径 */
    private static ?string $logPath = null;

    /**
     * 初始化日志路径
     * 通常在 bootstrap.php 中调用一次即可
     */
    public static function init(): void
    {
        self::$logPath = AppConfig::path('LOG_PATH', APP_PRIVATE_ROOT . '/storage/logs/app.log');
    }

    /**
     * 记录信息级别日志
     * 用于正常业务流程的追踪记录
     *
     * @param string $code     日志代码标识
     * @param array  $context  附加上下文数据
     * @return void
     */
    public static function info(string $code, array $context = []): void
    {
        self::write('info', $code, $context);
    }

    /**
     * 记录警告级别日志
     * 用于非致命但需关注的问题（如废弃API调用、边界情况）
     *
     * @param string $code     日志代码标识
     * @param array  $context  附加上下文数据
     * @return void
     */
    public static function warning(string $code, array $context = []): void
    {
        self::write('warning', $code, $context);
    }

    /**
     * 记录错误级别日志
     * 用于异常、失败操作、必须排查的问题
     *
     * @param string $code     日志代码标识
     * @param array  $context  附加上下文数据
     * @return void
     */
    public static function error(string $code, array $context = []): void
    {
        self::write('error', $code, $context);
    }

    /**
     * 写入日志条目（核心方法）
     *
     * 日志条目结构：
     * - level: 日志级别 (info/warning/error)
     * - time: ISO 8601 格式时间戳
     * - path: 当前请求的脚本路径
     * - code: 业务错误码或事件标识
     * - message: 可读消息
     * - context: 结构化附加数据
     *
     * @param string $level    日志级别
     * @param string $code     日志代码标识
     * @param array  $context  附加上下文数据
     * @return void
     */
    private static function write(string $level, string $code, array $context): void
    {
        // 如果未初始化，使用默认路径
        if (self::$logPath === null) {
            self::init();
        }

        // 构建日志条目
        $entry = [
            'level'   => $level,
            'time'    => date('c'), // ISO 8601: 2026-04-25T10:00:00+08:00
            'path'    => isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : 'cli',
            'code'    => $code,
            'message' => $context['message'] ?? $code,
            'context' => $context
        ];

        // 移除冗余的 message 字段（避免重复）
        unset($entry['context']['message']);

        // 编码为 JSON 行
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL;

        // 追加写入日志文件
        @file_put_contents(self::$logPath, $line, FILE_APPEND | LOCK_EX);
    }
}
