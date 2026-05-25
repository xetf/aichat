<?php

class ChatHttpToolExecutor implements ChatToolExecutorInterface {
    public function execute(array $tool, array $arguments, array $context = []): array {
        $config = is_array($tool['executor_config'] ?? null) ? $tool['executor_config'] : [];
        $settings = is_array($context['settings'] ?? null) ? $context['settings'] : [];
        $endpoint = trim((string)($config['endpoint'] ?? ''));
        if ($endpoint === '') {
            return $this->failed('TOOL_ENDPOINT_MISSING', 'HTTP 工具未配置 endpoint');
        }

        $method = strtoupper(trim((string)($config['method'] ?? 'POST')));
        if (!in_array($method, ['GET', 'POST'], true)) {
            return $this->failed('TOOL_HTTP_METHOD_UNSUPPORTED', 'HTTP 工具仅支持 GET/POST');
        }

        $timeout = max(1, min(60, (int)($settings['chat.http_tool_timeout_seconds'] ?? $tool['timeout_seconds'] ?? 10)));
        $maxBytes = max(1024, min(20 * 1024 * 1024, (int)($settings['chat.http_tool_max_response_bytes'] ?? 5242880)));
        $allowRedirects = !empty($settings['chat.http_tool_allow_redirects']);
        $maxRedirects = $allowRedirects ? max(0, min(5, (int)($settings['chat.http_tool_max_redirects'] ?? 0))) : 0;
        $blockPrivate = ($settings['chat.http_tool_block_private_ips'] ?? true) !== false;
        $allowedPorts = $this->parsePortAllowlist((string)($settings['chat.http_tool_port_allowlist'] ?? '80,443'));

        $payload = json_encode([
            'tool' => $tool['name'] ?? '',
            'arguments' => $arguments,
            'context' => $this->safeContext($context),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return $this->failed('TOOL_PAYLOAD_INVALID', 'HTTP 工具请求编码失败');
        }

        $currentUrl = $endpoint;
        $redirects = 0;
        while (true) {
            $guard = $this->validateUrl($currentUrl, $allowedPorts, $blockPrivate);
            if (($guard['status'] ?? '') !== 'ok') {
                return $this->failed((string)$guard['error_code'], (string)$guard['error'], ['url' => $currentUrl]);
            }

            $response = $this->request($currentUrl, $method, $payload, $timeout, $maxBytes, $config);
            if (($response['status'] ?? '') !== 'completed') {
                return $response;
            }

            $httpCode = (int)($response['metadata']['http_code'] ?? 0);
            if ($httpCode >= 300 && $httpCode < 400) {
                $location = trim((string)($response['metadata']['location'] ?? ''));
                if (!$allowRedirects || $redirects >= $maxRedirects || $location === '') {
                    return $this->failed('TOOL_HTTP_REDIRECT_BLOCKED', 'HTTP 工具重定向已被拦截', [
                        'http_code' => $httpCode,
                        'url' => $currentUrl,
                        'location' => $location,
                    ]);
                }
                $nextUrl = $this->resolveRedirectUrl($currentUrl, $location);
                if ($nextUrl === '') {
                    return $this->failed('TOOL_HTTP_REDIRECT_INVALID', 'HTTP 工具重定向地址无效', [
                        'http_code' => $httpCode,
                        'url' => $currentUrl,
                        'location' => $location,
                    ]);
                }
                $currentUrl = $nextUrl;
                $redirects++;
                continue;
            }

            return $response;
        }
    }

    private function request(string $endpoint, string $method, string $payload, int $timeout, int $maxBytes, array $config): array {
        $url = $endpoint;
        if ($method === 'GET') {
            $separator = strpos($url, '?') === false ? '?' : '&';
            $url .= $separator . http_build_query(['payload' => $payload]);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return $this->failed('TOOL_CURL_INIT_FAILED', 'HTTP 工具初始化失败');
        }

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if (isset($config['headers']) && is_array($config['headers'])) {
            foreach ($config['headers'] as $key => $value) {
                $key = trim((string)$key);
                $value = trim((string)$value);
                if ($key !== '' && $value !== '') {
                    $headers[] = $key . ': ' . $value;
                }
            }
        }

        $raw = '';
        $tooLarge = false;
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$raw, &$tooLarge, $maxBytes): int {
                if (strlen($raw) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $raw .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $ok = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $error = (string)curl_error($ch);
        curl_close($ch);

        if ($tooLarge) {
            return $this->failed('TOOL_HTTP_RESPONSE_TOO_LARGE', 'HTTP 工具响应超过大小上限', ['http_code' => $httpCode]);
        }
        if ($ok === false || $error !== '') {
            return $this->failed('TOOL_HTTP_REQUEST_FAILED', $error !== '' ? $error : 'HTTP 工具请求失败', ['http_code' => $httpCode]);
        }

        $headerText = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        $location = $this->headerValue($headerText, 'location');
        $metadata = ['http_code' => $httpCode];
        if ($location !== '') {
            $metadata['location'] = $location;
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            if ($httpCode >= 300 && $httpCode < 400) {
                return [
                    'status' => 'completed',
                    'type' => 'text',
                    'content' => '',
                    'metadata' => $metadata,
                ];
            }
            $decodedError = json_decode($body, true);
            $message = is_array($decodedError)
                ? (string)($decodedError['error'] ?? $decodedError['message'] ?? ('HTTP ' . $httpCode))
                : ('HTTP ' . $httpCode);
            return $this->failed('TOOL_HTTP_ERROR', $message, $metadata);
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return [
                'status' => 'completed',
                'type' => 'text',
                'content' => trim($body),
                'metadata' => $metadata,
            ];
        }
        if (!isset($decoded['status'])) {
            $decoded['status'] = 'completed';
        }
        if (!isset($decoded['type'])) {
            $decoded['type'] = 'json';
        }
        if (!isset($decoded['metadata']) || !is_array($decoded['metadata'])) {
            $decoded['metadata'] = [];
        }
        $decoded['metadata'] = array_merge($decoded['metadata'], $metadata);
        return $decoded;
    }

    private function validateUrl(string $url, array $allowedPorts, bool $blockPrivate): array {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $this->guardFailed('TOOL_HTTP_URL_INVALID', 'HTTP 工具 URL 无效');
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return $this->guardFailed('TOOL_HTTP_SCHEME_BLOCKED', 'HTTP 工具仅允许 http/https');
        }
        $host = trim((string)($parts['host'] ?? ''));
        if ($host === '' || $host === 'localhost' || preg_match('/\.local$/i', $host)) {
            return $this->guardFailed('TOOL_HTTP_HOST_BLOCKED', 'HTTP 工具目标 host 不允许');
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, $allowedPorts, true)) {
            return $this->guardFailed('TOOL_HTTP_PORT_BLOCKED', 'HTTP 工具目标端口不在白名单');
        }
        if ($blockPrivate) {
            $ips = $this->resolveHostIps($host);
            if (empty($ips)) {
                return $this->guardFailed('TOOL_HTTP_DNS_FAILED', 'HTTP 工具目标 DNS 解析失败');
            }
            foreach ($ips as $ip) {
                if (!$this->isPublicIp($ip)) {
                    return $this->guardFailed('TOOL_HTTP_PRIVATE_IP_BLOCKED', 'HTTP 工具目标解析到内网或保留 IP');
                }
            }
        }
        return ['status' => 'ok'];
    }

    private function resolveHostIps(string $host): array {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $ips = [];
        $aRecords = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (is_array($aRecords)) {
            foreach ($aRecords as $record) {
                foreach (['ip', 'ipv6'] as $key) {
                    if (!empty($record[$key]) && filter_var((string)$record[$key], FILTER_VALIDATE_IP)) {
                        $ips[] = (string)$record[$key];
                    }
                }
            }
        }
        if (empty($ips)) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                foreach ($fallback as $ip) {
                    if (filter_var((string)$ip, FILTER_VALIDATE_IP)) {
                        $ips[] = (string)$ip;
                    }
                }
            }
        }
        return array_values(array_unique($ips));
    }

    private function isPublicIp(string $ip): bool {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function parsePortAllowlist(string $raw): array {
        $ports = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            $port = (int)$part;
            if ($port > 0 && $port <= 65535) {
                $ports[] = $port;
            }
        }
        return $ports ?: [80, 443];
    }

    private function safeContext(array $context): array {
        return [
            'conversation_id' => (int)($context['conversation_id'] ?? 0),
            'assistant_message_id' => (int)($context['assistant_message_id'] ?? 0),
            'user_id' => (int)($context['user_id'] ?? 0),
            'agent_run_id' => (string)($context['agent_run_id'] ?? ''),
            'tool_run_id' => (int)($context['tool_run_id'] ?? 0),
        ];
    }

    private function headerValue(string $headers, string $name): string {
        foreach (preg_split('/\r\n|\n|\r/', $headers) ?: [] as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            if (strcasecmp(trim(substr($line, 0, $pos)), $name) === 0) {
                return trim(substr($line, $pos + 1));
            }
        }
        return '';
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $base = parse_url($baseUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            return '';
        }
        if (strpos($location, '//') === 0) {
            return $base['scheme'] . ':' . $location;
        }
        $prefix = $base['scheme'] . '://' . $base['host'];
        if (!empty($base['port'])) {
            $prefix .= ':' . (int)$base['port'];
        }
        if (strpos($location, '/') === 0) {
            return $prefix . $location;
        }
        $path = (string)($base['path'] ?? '/');
        $dir = rtrim(substr($path, 0, strrpos($path, '/') !== false ? strrpos($path, '/') + 1 : 1), '/');
        return $prefix . ($dir !== '' ? $dir : '') . '/' . $location;
    }

    private function failed(string $code, string $message, array $metadata = []): array {
        return [
            'status' => 'failed',
            'type' => 'text',
            'error_code' => $code,
            'error' => $message,
            'metadata' => $metadata,
        ];
    }

    private function guardFailed(string $code, string $message): array {
        return ['status' => 'failed', 'error_code' => $code, 'error' => $message];
    }
}
