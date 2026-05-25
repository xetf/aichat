<?php

class ChatProviderEndpointResolver {
    public const DEFAULT_ENDPOINT = '/v1/chat/completions';

    private const ALLOWED_ENDPOINTS = [
        '/v1/chat/completions',
        '/chat/completions',
        '/v1/responses',
        '/responses',
        '/v1/images/generations',
        '/images/generations',
        '/v1/images/edits',
        '/images/edits',
        '/v1/embeddings',
        '/embeddings',
    ];

    public static function allowedEndpoints(): array {
        return self::ALLOWED_ENDPOINTS;
    }

    public static function normalizeEndpointPath(string $endpointPath): string {
        $endpointPath = trim($endpointPath);
        if ($endpointPath === '') {
            return self::DEFAULT_ENDPOINT;
        }
        if (preg_match('#^https?://#i', $endpointPath)) {
            $endpointPath = (string)(parse_url($endpointPath, PHP_URL_PATH) ?: '');
        }
        $endpointPath = '/' . ltrim($endpointPath, '/');
        $endpointPath = preg_replace('#/+#', '/', $endpointPath) ?? $endpointPath;
        $endpointPath = preg_replace('#(?<!:)/+$#', '', $endpointPath) ?? $endpointPath;
        $lower = strtolower($endpointPath);
        foreach (self::ALLOWED_ENDPOINTS as $allowed) {
            if ($lower === $allowed) {
                return $allowed;
            }
        }
        return self::DEFAULT_ENDPOINT;
    }

    public static function normalizeBaseUrl(string $baseUrl): string {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === '') {
            return '';
        }
        return preg_replace('#(?<!:)/+$#', '', $baseUrl) ?? $baseUrl;
    }

    public static function endpointFromLegacy(string $baseUrl, array $capabilities = []): string {
        $capabilityEndpoint = self::endpointFromCapabilities($capabilities);
        if ($capabilityEndpoint !== '') {
            return $capabilityEndpoint;
        }

        $path = strtolower((string)(parse_url($baseUrl, PHP_URL_PATH) ?: ''));
        $endpoints = self::ALLOWED_ENDPOINTS;
        usort($endpoints, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });
        foreach ($endpoints as $endpoint) {
            if (preg_match('#' . preg_quote($endpoint, '#') . '/?$#i', $path)) {
                return $endpoint;
            }
        }

        return self::DEFAULT_ENDPOINT;
    }

    private static function endpointFromCapabilities(array $capabilities): string {
        $mode = strtolower(trim((string)($capabilities['output']['image_api'] ?? '')));
        if ($mode === 'images_generations') {
            return '/v1/images/generations';
        }
        if ($mode === 'images_edits') {
            return '/v1/images/edits';
        }
        if ($mode === 'responses') {
            return '/v1/responses';
        }
        if (!empty($capabilities['features']['embedding'])) {
            return '/v1/embeddings';
        }
        return '';
    }

    public static function stripKnownEndpoint(string $baseUrl): string {
        $baseUrl = self::normalizeBaseUrl($baseUrl);
        if ($baseUrl === '') {
            return '';
        }
        $endpoints = self::ALLOWED_ENDPOINTS;
        usort($endpoints, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });
        foreach ($endpoints as $endpoint) {
            $pattern = '#' . preg_quote($endpoint, '#') . '/?$#i';
            if (preg_match($pattern, (string)(parse_url($baseUrl, PHP_URL_PATH) ?: ''))) {
                $stripped = preg_replace($pattern, '', $baseUrl) ?? $baseUrl;
                return self::normalizeBaseUrl($stripped);
            }
        }
        return $baseUrl;
    }

    public static function resolveUrl(array $provider): string {
        $explicit = self::normalizeBaseUrl((string)($provider['endpoint_url'] ?? ''));
        $rawEndpointPath = trim((string)($provider['endpoint_path'] ?? ''));
        $baseUrl = self::normalizeBaseUrl((string)($provider['vendor_base_url'] ?? ''));
        if ($baseUrl === '') {
            $baseUrl = self::normalizeBaseUrl((string)($provider['base_url'] ?? ''));
        }
        $endpointPath = $rawEndpointPath !== ''
            ? self::normalizeEndpointPath($rawEndpointPath)
            : self::endpointFromLegacy($explicit !== '' ? $explicit : $baseUrl, is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : []);
        if ($baseUrl === '' && $explicit !== '') {
            $baseUrl = self::stripKnownEndpoint($explicit);
        }
        if ($baseUrl === '') {
            return $explicit;
        }
        $baseUrl = self::stripKnownEndpoint($baseUrl);
        return self::join($baseUrl, $endpointPath);
    }

    public static function join(string $baseUrl, string $endpointPath): string {
        $baseUrl = self::stripKnownEndpoint($baseUrl);
        if ($baseUrl === '') {
            return '';
        }
        $endpointPath = self::normalizeEndpointPath($endpointPath);
        $basePath = strtolower((string)(parse_url($baseUrl, PHP_URL_PATH) ?: ''));
        $baseHasV1 = preg_match('#/v\d+$#i', $basePath) === 1;
        $endpointHasV1 = strpos($endpointPath, '/v1/') === 0;

        if ($baseHasV1 && $endpointHasV1) {
            $endpointPath = preg_replace('#^/v1#i', '', $endpointPath) ?? $endpointPath;
        }
        return self::normalizeBaseUrl($baseUrl) . '/' . ltrim($endpointPath, '/');
    }

    public static function routeType(array $provider): string {
        $endpointPath = trim((string)($provider['endpoint_path'] ?? ''));
        if ($endpointPath === '') {
            $endpointPath = (string)(parse_url(self::resolveUrl($provider), PHP_URL_PATH) ?: '');
        }
        $endpointPath = '/' . ltrim(strtolower(trim($endpointPath)), '/');
        if (preg_match('#/images/generations/?$#', $endpointPath)) {
            return 'images_generations';
        }
        if (preg_match('#/images/edits/?$#', $endpointPath)) {
            return 'images_edits';
        }
        if (preg_match('#/responses/?$#', $endpointPath)) {
            return 'responses';
        }
        if (preg_match('#/embeddings/?$#', $endpointPath)) {
            return 'embeddings';
        }
        return 'chat_completions';
    }
}
