<?php
/**
 * @file Response.php
 * @brief 统一 JSON 响应工具类 - 所有 API 必须通过此类输出响应
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 响应格式规范：
 * {
 *   "success": true|false,
 *   "data": {},
 *   "message": "用户可读消息",
 *   "error": { "code": "ERROR_CODE", "detail": "详细信息(仅开发环境)" },
 *   "meta": {}
 * }
 */

class Response
{
    /**
     * 输出成功响应
     *
     * @param mixed      $data    响应数据（任意可JSON序列化的值）
     * @param string     $message 用户可读的成功消息
     * @param array      $meta    元数据（分页信息等）
     * @param int        $status  HTTP 状态码，默认 200
     * @return void
     */
    public static function success(mixed $data = null, string $message = 'ok', array $meta = [], int $status = 200): void
    {
        self::send([
            'success' => true,
            'data'    => $data,
            'message' => $message,
            'error'   => null,
            'meta'    => $meta
        ], $status);
    }

    /**
     * 输出错误响应
     *
     * @param string      $code   错误码（供前端程序判断）
     * @param string      $message 用户可读的错误消息
     * @param int         $status HTTP 状态码，默认 400
     * @param string|null $detail 详细错误信息（仅开发环境返回给前端）
     * @param array       $meta   元数据
     * @return void
     */
    public static function error(string $code, string $message, int $status = 400, ?string $detail = null, array $meta = []): void
    {
        $error = [
            'code' => $code
        ];

        // 详细信息仅在生产关闭调试时隐藏
        if (AppConfig::isDebug() && $detail !== null) {
            $error['detail'] = $detail;
        } else if (!AppConfig::isDebug() && $detail !== null) {
            // 生产环境下记录详细日志但不返回给前端
            if (function_exists('AppLogger::warning')) {
                AppLogger::warning($code, ['hidden_detail' => $detail]);
            }
            $error['detail'] = null;
        }

        self::send([
            'success' => false,
            'data'    => null,
            'message' => $message,
            'error'   => $error,
            'meta'    => $meta
        ], $status);
    }

    /**
     * 发送 JSON 响应并终止请求
     *
     * @param array $responseBody 响应体数组
     * @param int   $httpStatus   HTTP 状态码
     * @return void
     */
    private static function send(array $responseBody, int $httpStatus): void
    {
        // 设置响应头
        http_response_code($httpStatus);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');

        // 输出 JSON
        echo json_encode($responseBody, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        // 确保输出缓冲区刷新并结束请求
        if (ob_get_level()) {
            ob_end_flush();
        }

        exit;
    }
}
