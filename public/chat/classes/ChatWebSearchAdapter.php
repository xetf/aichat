<?php

class ChatWebSearchAdapter {
    private const ALLOWED_METHODS = ['GET', 'POST'];
    private const ALLOWED_AUTH_TYPES = ['none', 'bearer', 'header', 'query', 'body'];
    private const BLOCKED_HEADERS = ['host', 'content-length', 'transfer-encoding', 'connection'];
    private const ALLOWED_TEMPLATE_VARS = ['query', 'count', 'api_key'];
    private const FALLBACK_TITLE_KEYS = ['title', 'name', 'headline'];
    private const FALLBACK_URL_KEYS = ['url', 'link', 'href'];
    private const FALLBACK_SNIPPET_KEYS = ['snippet', 'content', 'summary', 'description'];

    public static function decode(string $json): array {
        if ($json === '' || $json === '{}') {
            return ['status' => 'ok', 'adapter' => []];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [
                'status' => 'failed',
                'error_code' => 'SEARCH_ADAPTER_INVALID',
                'error' => '适配器 JSON 解析失败',
            ];
        }
        return self::validate($decoded);
    }

    public static function isEmpty(string $json): bool {
        $trimmed = trim($json);
        if ($trimmed === '' || $trimmed === '{}') {
            return true;
        }
        $decoded = json_decode($trimmed, true);
        return !is_array($decoded) || empty($decoded);
    }

    public static function normalize(array $adapter): array {
        $normalized = [];
        $normalized['version'] = (int)($adapter['version'] ?? 1);
        $normalized['method'] = strtoupper(trim((string)($adapter['method'] ?? 'GET')));
        $normalized['url'] = trim((string)($adapter['url'] ?? ''));
        $normalized['headers'] = self::assertAssocArray($adapter['headers'] ?? []);
        $normalized['query_params'] = self::assertAssocArray($adapter['query_params'] ?? []);
        $normalized['json_body'] = self::assertAssocArray($adapter['json_body'] ?? []);
        $normalized['auth'] = self::normalizeAuth($adapter['auth'] ?? []);
        $normalized['results_path'] = trim((string)($adapter['results_path'] ?? ''));
        $normalized['item_paths'] = self::normalizeItemPaths($adapter['item_paths'] ?? []);
        $normalized['notes'] = trim((string)($adapter['notes'] ?? ''));
        return $normalized;
    }

    public static function validate(array $adapter): array {
        $adapter = self::normalize($adapter);

        if ($adapter['version'] !== 1) {
            return [
                'status' => 'failed',
                'error_code' => 'SEARCH_ADAPTER_INVALID',
                'error' => '适配器 version 必须是 1',
            ];
        }

        if (!in_array($adapter['method'], self::ALLOWED_METHODS, true)) {
            return [
                'status' => 'failed',
                'error_code' => 'WEB_SEARCH_ADAPTER_UNSUPPORTED_METHOD',
                'error' => '不支持的 HTTP 方法：' . $adapter['method'] . '，只允许 GET 或 POST',
            ];
        }

        if ($adapter['url'] === '') {
            return [
                'status' => 'failed',
                'error_code' => 'WEB_SEARCH_ADAPTER_URL_MISSING',
                'error' => '适配器缺少 url 字段',
            ];
        }

        $headersValid = self::sanitizeHeaders($adapter['headers']);
        if ($headersValid['status'] === 'failed') {
            return $headersValid;
        }
        $adapter['headers'] = $headersValid['headers'];

        $templateValid = self::assertAllowedTemplateVariables($adapter);
        if ($templateValid['status'] === 'failed') {
            return $templateValid;
        }

        $auth = $adapter['auth'] ?? ['type' => 'none'];
        if (($auth['type'] ?? 'none') === 'header') {
            $target = $auth['target'] ?? '';
            if ($target !== '' && !preg_match('/^[A-Za-z0-9-]+$/', $target)) {
                return [
                    'status' => 'failed',
                    'error_code' => 'WEB_SEARCH_ADAPTER_HEADER_BLOCKED',
                    'error' => '鉴权目标头名称不合法：' . $target,
                ];
            }
        }

        if ($adapter['results_path'] === '') {
            return [
                'status' => 'failed',
                'error_code' => 'SEARCH_ADAPTER_INVALID',
                'error' => '适配器缺少 results_path 字段',
            ];
        }

        foreach (['title', 'url', 'snippet'] as $key) {
            if (!array_key_exists($key, $adapter['item_paths'])) {
                return [
                    'status' => 'failed',
                    'error_code' => 'SEARCH_ADAPTER_INVALID',
                    'error' => '适配器 item_paths 缺少 ' . $key . ' 字段',
                ];
            }
        }

        return ['status' => 'ok', 'adapter' => $adapter];
    }

    public static function formatJson(array $adapter): string {
        return json_encode($adapter, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    public static function buildRequest(array $adapter, string $query, int $count, string $apiKey, string $endpointOverride = ''): array {
        $url = $endpointOverride !== '' ? $endpointOverride : $adapter['url'];
        $url = self::applyTemplateRecursive($url, $query, $count, $apiKey);

        $queryParams = self::applyTemplateRecursive($adapter['query_params'] ?? [], $query, $count, $apiKey);
        if (!empty($queryParams)) {
            $url = self::appendQueryParams($url, $queryParams);
        }

        $headers = self::applyTemplateRecursive($adapter['headers'] ?? [], $query, $count, $apiKey);
        $headers = self::sanitizeHeaders($headers);
        if ($headers['status'] === 'failed') {
            return $headers;
        }
        $headers = $headers['headers'];

        $jsonBody = self::applyTemplateRecursive($adapter['json_body'] ?? [], $query, $count, $apiKey);
        $auth = $adapter['auth'] ?? ['type' => 'none'];
        $authResult = self::applyAuth($auth, $headers, $url, $jsonBody, $query, $count, $apiKey);
        if ($authResult['status'] === 'failed') {
            return $authResult;
        }
        $headers = $authResult['headers'];
        $url = $authResult['url'];
        $jsonBody = $authResult['json_body'];

        $payload = null;
        if ($adapter['method'] === 'POST' && !empty($jsonBody)) {
            $payload = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!isset($headers['Content-Type'])) {
                $headers['Content-Type'] = 'application/json';
            }
        }

        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = $key . ': ' . $value;
        }

        return [
            'status' => 'ok',
            'method' => $adapter['method'],
            'url' => $url,
            'headers' => $headerLines,
            'payload' => $payload,
        ];
    }

    public static function extractItems(array $adapter, array $responseJson, int $count): array {
        $resultsPath = trim((string)($adapter['results_path'] ?? ''));
        $itemPaths = is_array($adapter['item_paths'] ?? null) ? $adapter['item_paths'] : [];

        $items = [];
        if ($resultsPath !== '') {
            $items = self::readPath($responseJson, $resultsPath);
        }
        if (!is_array($items)) {
            return [
                'status' => 'failed',
                'error_code' => 'WEB_SEARCH_PARSE_FAILED',
                'error' => 'results_path 未能定位到数组：' . $resultsPath,
            ];
        }

        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = self::extractFieldWithFallback($item, $itemPaths['title'] ?? '', self::FALLBACK_TITLE_KEYS);
            $url = self::extractFieldWithFallback($item, $itemPaths['url'] ?? '', self::FALLBACK_URL_KEYS);
            $snippet = self::extractFieldWithFallback($item, $itemPaths['snippet'] ?? '', self::FALLBACK_SNIPPET_KEYS);
            $result[] = [
                'title' => self::limitText(self::cleanText((string)$title), 120),
                'url' => trim((string)$url),
                'snippet' => self::limitText(self::cleanText((string)$snippet), 300),
            ];
            if (count($result) >= $count) {
                break;
            }
        }

        return ['status' => 'ok', 'items' => $result];
    }

    private static function normalizeAuth(array $auth): array {
        $type = strtolower(trim((string)($auth['type'] ?? 'none')));
        if (!in_array($type, self::ALLOWED_AUTH_TYPES, true)) {
            $type = 'none';
        }
        return [
            'type' => $type,
            'target' => trim((string)($auth['target'] ?? '')),
            'value_template' => trim((string)($auth['value_template'] ?? '{api_key}')),
        ];
    }

    private static function normalizeItemPaths(array $paths): array {
        $normalized = [];
        foreach (['title', 'url', 'snippet'] as $key) {
            $normalized[$key] = trim((string)($paths[$key] ?? ''));
        }
        return $normalized;
    }

    private static function assertAssocArray($value): array {
        if (!is_array($value)) {
            return [];
        }
        if (array_values($value) === $value) {
            return [];
        }
        $result = [];
        foreach ($value as $k => $v) {
            $result[(string)$k] = $v;
        }
        return $result;
    }

    private static function sanitizeHeaders(array $headers): array {
        $result = [];
        foreach ($headers as $key => $value) {
            $key = trim((string)$key);
            $lower = strtolower($key);
            if ($key === '' || in_array($lower, self::BLOCKED_HEADERS, true)) {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9-]+$/', $key)) {
                return [
                    'status' => 'failed',
                    'error_code' => 'WEB_SEARCH_ADAPTER_HEADER_BLOCKED',
                    'error' => '非法请求头名称：' . $key,
                ];
            }
            $result[$key] = trim((string)$value);
        }
        return ['status' => 'ok', 'headers' => $result];
    }

    private static function assertAllowedTemplateVariables(array $adapter): array {
        $fields = [
            $adapter['url'] ?? '',
        ];
        foreach (($adapter['headers'] ?? []) as $v) {
            $fields[] = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        foreach (($adapter['query_params'] ?? []) as $v) {
            $fields[] = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        foreach (($adapter['json_body'] ?? []) as $v) {
            $fields[] = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE);
        }
        $authTemplate = $adapter['auth']['value_template'] ?? '';
        if (is_string($authTemplate)) {
            $fields[] = $authTemplate;
        }

        foreach ($fields as $text) {
            if (!is_string($text)) {
                continue;
            }
            if (preg_match_all('/\{([A-Za-z0-9_]+)\}/', $text, $matches)) {
                foreach ($matches[1] as $var) {
                    if (!in_array($var, self::ALLOWED_TEMPLATE_VARS, true)) {
                        return [
                            'status' => 'failed',
                            'error_code' => 'SEARCH_ADAPTER_INVALID',
                            'error' => '适配器包含不允许的模板变量：{' . $var . '}',
                        ];
                    }
                }
            }
        }
        return ['status' => 'ok'];
    }

    private static function applyTemplateRecursive($value, string $query, int $count, string $apiKey) {
        if (is_string($value)) {
            return str_replace(['{query}', '{count}', '{api_key}'], [$query, (string)$count, $apiKey], $value);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $newKey = is_string($k) ? str_replace(['{query}', '{count}', '{api_key}'], [$query, (string)$count, $apiKey], $k) : $k;
                $result[$newKey] = self::applyTemplateRecursive($v, $query, $count, $apiKey);
            }
            return $result;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }
        return $value;
    }

    private static function appendQueryParams(string $url, array $params): string {
        if (empty($params)) {
            return $url;
        }
        $sep = strpos($url, '?') === false ? '?' : '&';
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = urlencode((string)$k) . '=' . urlencode((string)$v);
        }
        return $url . $sep . implode('&', $pairs);
    }

    private static function applyAuth(array $auth, array $headers, string $url, array $jsonBody, string $query, int $count, string $apiKey): array {
        $type = $auth['type'] ?? 'none';
        $target = $auth['target'] ?? '';
        $template = $auth['value_template'] ?? '{api_key}';
        $value = str_replace(['{query}', '{count}', '{api_key}'], [$query, (string)$count, $apiKey], $template);

        switch ($type) {
            case 'bearer':
                $headers['Authorization'] = 'Bearer ' . $value;
                break;
            case 'header':
                if ($target !== '') {
                    $headers[$target] = $value;
                }
                break;
            case 'query':
                if ($target !== '') {
                    $url = self::appendQueryParams($url, [$target => $value]);
                }
                break;
            case 'body':
                if ($target !== '') {
                    $jsonBody[$target] = $value;
                }
                break;
        }

        return ['status' => 'ok', 'headers' => $headers, 'url' => $url, 'json_body' => $jsonBody];
    }

    private static function readPath(array $data, string $path) {
        $parts = explode('.', $path);
        $current = $data;
        foreach ($parts as $part) {
            if (!is_array($current)) {
                return null;
            }
            if (array_key_exists($part, $current)) {
                $current = $current[$part];
            } elseif (is_numeric($part) && array_key_exists((int)$part, $current)) {
                $current = $current[(int)$part];
            } else {
                return null;
            }
        }
        return $current;
    }

    private static function extractFieldWithFallback(array $item, string $primaryPath, array $fallbackKeys): string {
        if ($primaryPath !== '') {
            $value = self::readPath($item, $primaryPath);
            if ($value !== null && (is_string($value) || is_numeric($value))) {
                return (string)$value;
            }
        }
        foreach ($fallbackKeys as $key) {
            if (array_key_exists($key, $item) && (is_string($item[$key]) || is_numeric($item[$key]))) {
                return (string)$item[$key];
            }
        }
        return '';
    }

    private static function cleanText(string $text): string {
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        return trim($text);
    }

    private static function limitText(string $text, int $maxChars): string {
        if ($maxChars <= 0) {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $maxChars ? mb_substr($text, 0, $maxChars, 'UTF-8') . '…' : $text;
        }
        return strlen($text) > $maxChars ? substr($text, 0, $maxChars) . '…' : $text;
    }
}
