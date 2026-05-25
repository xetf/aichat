<?php
/**
 * @file RequestContext.php
 * @brief API 请求上下文工具。负责读取匿名身份标识和 JSON 请求体。
 * @author Marx-Nexus Team
 * @version 1.0.0
 */

class RequestContext {
    /**
     * 获取当前请求携带的匿名身份标识。
     *
     * @return string 有效的 client_id
     */
    public static function getClientId() {
        $clientId = '';

        if (!empty($_SERVER['HTTP_X_CLIENT_ID'])) {
            $clientId = trim((string) $_SERVER['HTTP_X_CLIENT_ID']);
        }

        if (!self::isValidClientId($clientId)) {
            throw new InvalidArgumentException('缺少有效的客户端身份标识');
        }

        return $clientId;
    }

    /**
     * 读取并解析 JSON 请求体。
     *
     * @return array 解析后的请求体数组
     */
    public static function readJsonBody() {
        $rawBody = file_get_contents('php://input');
        if ($rawBody === false || trim($rawBody) === '') {
            return [];
        }

        $decodedBody = json_decode($rawBody, true);
        if (!is_array($decodedBody)) {
            throw new InvalidArgumentException('请求体必须是合法的 JSON 对象');
        }

        return $decodedBody;
    }

    /**
     * 校验匿名身份标识格式。
     *
     * @param string $clientId 待校验的身份标识
     * @return bool 是否通过校验
     */
    private static function isValidClientId($clientId) {
        return is_string($clientId)
            && preg_match('/^client_[a-z0-9]+_[a-z0-9]+$/', $clientId) === 1;
    }
}
