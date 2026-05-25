<?php

require_once __DIR__ . '/../bootstrap.php';
require_once API_DIR . '/classes/Permission.php';

chatRequireMethod(['GET', 'POST', 'PUT', 'DELETE']);
Permission::requireSuperAdmin();

$chatPdo = ChatDatabase::getInstance()->getPDO();
$settingsRepo = new ChatSettingsRepository($chatPdo);
$method = $_SERVER['REQUEST_METHOD'];
$updatedBy = SessionManager::getUserId();

try {
    if ($method === 'GET') {
        $action = trim((string)($_GET['action'] ?? ''));
        if ($action === 'presets') {
            $presets = ChatModelPresets::presets();
            $clean = [];
            foreach ($presets as $key => $preset) {
                $clean[] = array_merge(['key' => $key], $preset);
            }
            Response::success(['presets' => $clean]);
            exit;
        }

        if ($action === 'detect') {
            $modelId = trim((string)($_GET['model'] ?? ''));
            if ($modelId === '') {
                Response::error('VALIDATION_FAILED', '需要指定模型 ID', 400);
                exit;
            }
            $hit = ChatModelPresets::detect($modelId);
            if ($hit === null) {
                Response::success([
                    'matched' => false,
                    'capabilities' => ChatModelPresets::baseDefaults(),
                ]);
                exit;
            }
            Response::success([
                'matched' => true,
                'matched_preset' => $hit['_matched_preset'] ?? '',
                'matched_pattern' => $hit['_matched_pattern'] ?? '',
                'preset' => $hit,
                'capabilities' => $hit['capabilities'] ?? ChatModelPresets::baseDefaults(),
            ]);
            exit;
        }

        if ($action === 'users') {
            $inspector = new ChatContextInspector($chatPdo);
            Response::success(['users' => $inspector->listUsers(Database::getInstance()->getPDO(), 200)]);
            exit;
        }

        if ($action === 'allowlist') {
            $scopeType = trim((string)($_GET['scope_type'] ?? 'model'));
            $scopeId = (int)($_GET['scope_id'] ?? 0);
            Response::success([
                'scope_type' => $scopeType === 'vendor' ? 'vendor' : 'model',
                'scope_id' => $scopeId,
                'user_ids' => $settingsRepo->listAllowlist($scopeType, $scopeId),
            ]);
            exit;
        }

        $payload = chatProvidersPayload($settingsRepo, (int)($_GET['user_id'] ?? 0));
        Response::success($payload);
        exit;
    }

    $body = chatReadJsonBody();
    $action = trim((string)($_GET['action'] ?? $body['action'] ?? ''));

    if ($method === 'POST' && $action === 'test') {
        $provider = is_array($body['provider'] ?? null) ? $body['provider'] : $body;
        $provider = chatProviderTestPayload($settingsRepo, $provider);
        Response::success([
            'result' => chatTestProviderEndpoint($provider),
        ]);
        exit;
    }

    if ($method === 'POST' && $action === 'probe_endpoints') {
        $provider = is_array($body['provider'] ?? null) ? $body['provider'] : $body;
        $provider = chatProviderTestPayload($settingsRepo, $provider);
        $results = [];
        foreach (ChatProviderEndpointResolver::allowedEndpoints() as $endpointPath) {
            $candidate = $provider;
            $candidate['endpoint_path'] = $endpointPath;
            $results[] = chatTestProviderEndpoint($candidate);
        }
        Response::success(['results' => $results]);
        exit;
    }

    if ($method === 'POST' && $action === 'test_embedding') {
        $provider = is_array($body['provider'] ?? null) ? $body['provider'] : $body;
        $provider = chatProviderTestPayload($settingsRepo, $provider);
        if (is_string($provider['capabilities'] ?? null)) {
            $decoded = json_decode($provider['capabilities'], true);
            $provider['capabilities'] = is_array($decoded) ? $decoded : [];
        }
        if (is_string($provider['extra_headers'] ?? null)) {
            $decoded = json_decode($provider['extra_headers'], true);
            $provider['extra_headers'] = is_array($decoded) ? $decoded : [];
        }

        $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
        $embedCfg = is_array($caps['embedding'] ?? null) ? $caps['embedding'] : [];
        $embedModel = trim((string)($embedCfg['model'] ?? ''));
        if ($embedModel === '') {
            $embedModel = trim((string)($provider['model'] ?? ''));
        }
        if ($embedModel === '') {
            Response::error('VALIDATION_FAILED', '请先填写 Embedding 模型名，或勾选 Embedding 向量化', 400);
            exit;
        }
        if (trim((string)($provider['api_key'] ?? '')) === '') {
            Response::error('VALIDATION_FAILED', '请先配置厂商 API Key', 400);
            exit;
        }
        if (ChatProviderEndpointResolver::resolveUrl($provider) === '') {
            Response::error('VALIDATION_FAILED', '请先配置厂商接口地址', 400);
            exit;
        }

        $provider['model'] = $embedModel;
        $provider['capabilities']['embedding']['model'] = $embedModel;

        try {
            $client = new ChatEmbeddingClient($provider);
            $resp = $client->embed(['ping']);
            $endpoint = $client->getEndpoint();
            if (($resp['status'] ?? '') === 'success') {
                Response::success([
                    'result' => [
                        'status' => 'success',
                        'message' => 'Embedding 端点连通正常',
                        'endpoint' => $endpoint,
                        'model' => $embedModel,
                        'dim' => (int)($resp['dim'] ?? 0),
                    ],
                ]);
            } else {
                Response::success([
                    'result' => [
                        'status' => 'error',
                        'message' => (string)($resp['message'] ?? '未知错误'),
                        'endpoint' => $endpoint,
                        'model' => $embedModel,
                    ],
                ]);
            }
        } catch (Throwable $e) {
            Response::success([
                'result' => [
                    'status' => 'error',
                    'message' => $e->getMessage(),
                    'model' => $embedModel,
                ],
            ]);
        }
        exit;
    }

    if ($method === 'POST' && $action === 'save_vendor') {
        $vendor = is_array($body['vendor'] ?? null) ? $body['vendor'] : $body;
        $saved = $settingsRepo->saveVendor($vendor, $updatedBy);
        Response::success(array_merge(['vendor' => $saved], chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0))), '厂商配置已保存');
        exit;
    }

    if ($method === 'POST' && $action === 'delete_vendor') {
        $vendorId = (int)($body['id'] ?? $body['vendor_id'] ?? 0);
        if ($vendorId <= 0) {
            Response::error('VALIDATION_FAILED', '缺少厂商 ID', 400);
            exit;
        }
        $settingsRepo->deleteVendor($vendorId);
        Response::success(chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0)), '厂商已删除');
        exit;
    }

    if ($method === 'POST' && $action === 'set_visibility') {
        $userId = (int)($body['user_id'] ?? 0);
        $scopeType = trim((string)($body['scope_type'] ?? 'model'));
        $scopeId = (int)($body['scope_id'] ?? 0);
        $visibility = trim((string)($body['visibility'] ?? 'deny'));
        if ($visibility === 'allow') {
            $allowed = !empty($body['allowed']);
            $rules = $settingsRepo->setAllowRule($userId, $scopeType, $scopeId, $allowed);
        } else {
            $visibility = 'deny';
            $hidden = !empty($body['hidden']);
            $rules = $settingsRepo->setVisibilityRule($userId, $scopeType, $scopeId, $hidden);
        }
        Response::success(array_merge([
            'visibility_rules' => $rules,
            'effective_providers' => $settingsRepo->getModelOptions(true, $userId),
        ], chatProvidersPayload($settingsRepo, $userId)), chatVisibilityMessage($visibility, $body));
        exit;
    }

    if ($method === 'POST' && $action === 'set_allowlist') {
        $scopeType = trim((string)($body['scope_type'] ?? 'model'));
        $scopeId = (int)($body['scope_id'] ?? 0);
        $userIds = is_array($body['user_ids'] ?? null) ? $body['user_ids'] : [];
        $allowlist = $settingsRepo->replaceAllowlist($scopeType, $scopeId, $userIds);
        Response::success(array_merge([
            'allowlist' => $allowlist,
        ], chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0))), '开放名单已保存');
        exit;
    }

    if ($method === 'POST' && $action === 'reorder') {
        $providerId = isset($body['id']) ? (int)$body['id'] : 0;
        $direction = (string)($body['direction'] ?? '');
        if ($providerId <= 0 || !in_array($direction, ['up', 'down'], true)) {
            Response::error('VALIDATION_FAILED', '参数不完整：需要 id 和 direction (up/down)', 400);
            exit;
        }
        $providers = $settingsRepo->moveProvider($providerId, $direction);
        Response::success(array_merge(['providers' => $providers], chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0))), '已调整顺序');
        exit;
    }

    if ($method === 'POST' && $action === 'reorder_frontend') {
        $providerId = isset($body['id']) ? (int)$body['id'] : 0;
        $targetId = isset($body['target_id']) ? (int)$body['target_id'] : 0;
        $direction = (string)($body['direction'] ?? '');
        if ($providerId <= 0 || !in_array($direction, ['up', 'down'], true)) {
            Response::error('VALIDATION_FAILED', '参数不完整：需要 id 和 direction (up/down)', 400);
            exit;
        }
        $providers = $targetId > 0
            ? $settingsRepo->swapProviderFrontend($providerId, $targetId)
            : $settingsRepo->moveProviderFrontend($providerId, $direction);
        Response::success(array_merge(['providers' => $providers], chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0))), '已调整前台模型排序');
        exit;
    }

    if ($method === 'POST' && $action === 'set-default') {
        $providerId = isset($body['id']) ? (int)$body['id'] : 0;
        if ($providerId <= 0) {
            Response::error('VALIDATION_FAILED', '缺少模型 ID', 400);
            exit;
        }
        $provider = $settingsRepo->setDefaultProvider($providerId, $updatedBy);
        Response::success(array_merge(['provider' => $provider], chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0))), '已设为默认');
        exit;
    }

    if ($method === 'POST') {
        unset($body['id']);
        $saved = $settingsRepo->saveProvider($body, $updatedBy);
        Response::success(array_merge(['provider' => $saved], chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0))), '模型已新增');
        exit;
    }

    if ($method === 'PUT') {
        if (empty($body['id'])) {
            Response::error('VALIDATION_FAILED', '缺少模型 ID', 400);
            exit;
        }
        $saved = $settingsRepo->saveProvider($body, $updatedBy);
        Response::success(array_merge(['provider' => $saved], chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0))), '模型已保存');
        exit;
    }

    if ($method === 'DELETE') {
        $scope = trim((string)($_GET['scope'] ?? $body['scope'] ?? 'model'));
        if ($scope === 'vendor') {
            $vendorId = isset($_GET['id']) ? (int)$_GET['id'] : (int)($body['id'] ?? $body['vendor_id'] ?? 0);
            if ($vendorId <= 0) {
                Response::error('VALIDATION_FAILED', '缺少厂商 ID', 400);
                exit;
            }
            $settingsRepo->deleteVendor($vendorId);
            Response::success(chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0)), '厂商已删除');
            exit;
        }

        $providerId = isset($_GET['id']) ? (int)$_GET['id'] : (isset($body['id']) ? (int)$body['id'] : 0);
        if ($providerId <= 0) {
            Response::error('VALIDATION_FAILED', '缺少模型 ID', 400);
            exit;
        }
        $settingsRepo->deleteProvider($providerId);
        Response::success(chatProvidersPayload($settingsRepo, (int)($body['user_id'] ?? 0)), '模型已删除');
        exit;
    }

    Response::error('METHOD_NOT_ALLOWED', '不支持的请求', 405);
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_ADMIN_PROVIDERS_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '模型配置操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

function chatProvidersPayload(ChatSettingsRepository $repo, int $userId = 0): array {
    $summary = $repo->listVisibilitySummary($userId > 0 ? $userId : null);
    $payload = [
        'vendors' => chatAttachVisibilitySummary($repo->listVendors(false), 'vendor', $summary),
        'providers' => chatAttachVisibilitySummary($repo->listProviders(false), 'model', $summary),
        'visibility_summary' => $summary,
    ];
    if ($userId > 0) {
        $payload['visibility_rules'] = $repo->listVisibilityRules($userId);
        $payload['effective_providers'] = $repo->getModelOptions(true, $userId);
    }
    return $payload;
}

function chatAttachVisibilitySummary(array $items, string $scopeType, array $summary): array {
    foreach ($items as &$item) {
        $scopeId = (int)($item['id'] ?? 0);
        $entry = $summary[$scopeType][$scopeId] ?? [];
        $item['visibility_allow_count'] = (int)($entry['allow_count'] ?? 0);
        $item['visibility_deny_count'] = (int)($entry['deny_count'] ?? 0);
        $item['visibility_restricted'] = $item['visibility_allow_count'] > 0 ? 1 : 0;
        $item['current_user_allowed'] = !empty($entry['current_user_allowed']) ? 1 : 0;
        $item['current_user_denied'] = !empty($entry['current_user_denied']) ? 1 : 0;
        $item['allow_user_ids'] = array_values(array_map('intval', $entry['allow_user_ids'] ?? []));
    }
    unset($item);
    return $items;
}

function chatVisibilityMessage(string $visibility, array $body): string {
    if ($visibility === 'allow') {
        return !empty($body['allowed']) ? '已加入开放名单' : '已移出开放名单';
    }
    return !empty($body['hidden']) ? '已对该用户隐藏' : '已取消该用户隐藏';
}

function chatProviderTestPayload(ChatSettingsRepository $repo, array $provider): array {
    $providerId = isset($provider['id']) && $provider['id'] !== '' ? (int)$provider['id'] : 0;
    $vendorId = isset($provider['vendor_id']) && $provider['vendor_id'] !== '' ? (int)$provider['vendor_id'] : 0;

    if ($providerId > 0) {
        $current = $repo->getProvider(true, $providerId);
        if ($current) {
            $provider = chatMergeProviderDefaults($provider, $current);
            if (!empty($current['vendor_base_url'])) {
                $provider['base_url'] = $current['vendor_base_url'];
            }
            $vendorId = (int)($provider['vendor_id'] ?? $vendorId);
        }
    }

    if ($vendorId > 0) {
        $vendor = $repo->getVendor($vendorId, true);
        if ($vendor) {
            if (trim((string)($provider['provider_type'] ?? '')) === '') {
                $provider['provider_type'] = $vendor['provider_type'] ?? '';
            }
            $provider['base_url'] = $vendor['base_url'] ?? '';
            if (trim((string)($provider['api_key'] ?? '')) === '') {
                $provider['api_key'] = $vendor['api_key'] ?? '';
            }
        }
        if (trim((string)($provider['model'] ?? '')) === '') {
            foreach ($repo->listProviders(true) as $candidate) {
                if ((int)($candidate['vendor_id'] ?? 0) === $vendorId) {
                    $provider = chatMergeProviderDefaults($provider, $candidate);
                    if (!empty($candidate['vendor_base_url'])) {
                        $provider['base_url'] = $candidate['vendor_base_url'];
                    }
                    break;
                }
            }
        }
    }

    $provider = chatMergeProviderDefaults($provider, [
        'provider_type' => '',
        'base_url' => '',
        'endpoint_path' => ChatProviderEndpointResolver::DEFAULT_ENDPOINT,
        'api_key' => '',
        'model' => '',
        'extra_params' => '{}',
        'extra_headers' => '{}',
    ]);

    $provider['extra_params'] = chatJsonText($provider['extra_params'] ?? '{}');
    $provider['extra_headers'] = chatJsonText($provider['extra_headers'] ?? '{}');
    if (!empty($provider['vendor_base_url'])) {
        $provider['base_url'] = $provider['vendor_base_url'];
    }
    if (isset($provider['capabilities']) && !is_array($provider['capabilities'])) {
        $decoded = json_decode((string)$provider['capabilities'], true);
        $provider['capabilities'] = is_array($decoded) ? $decoded : [];
    }
    $provider['endpoint_path'] = ChatProviderEndpointResolver::normalizeEndpointPath((string)($provider['endpoint_path'] ?? ''));
    $provider['endpoint_url'] = ChatProviderEndpointResolver::resolveUrl($provider);

    unset($provider['id']);
    return $provider;
}

function chatMergeProviderDefaults(array $input, array $defaults): array {
    foreach (['provider_type', 'base_url', 'vendor_base_url', 'endpoint_path', 'api_key', 'model', 'extra_params', 'extra_headers', 'capabilities'] as $key) {
        $value = $input[$key] ?? null;
        $empty = $value === null || (is_string($value) && trim($value) === '') || (is_array($value) && empty($value));
        if ($empty && array_key_exists($key, $defaults)) {
            $input[$key] = $defaults[$key];
        }
    }
    return $input;
}

function chatJsonText($value): string {
    if (is_array($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
    }
    $text = trim((string)$value);
    return $text === '' ? '{}' : $text;
}

function chatTestProviderEndpoint(array $provider): array {
    $provider['endpoint_path'] = ChatProviderEndpointResolver::normalizeEndpointPath((string)($provider['endpoint_path'] ?? ''));
    $provider['endpoint_url'] = ChatProviderEndpointResolver::resolveUrl($provider);
    $url = (string)($provider['endpoint_url'] ?? '');
    $apiKey = trim((string)($provider['api_key'] ?? ''));
    $model = trim((string)($provider['model'] ?? ''));
    $endpointPath = (string)($provider['endpoint_path'] ?? '');
    if ($url === '') {
        return chatEndpointResult(false, 0, '厂商根地址不能为空', $endpointPath, $url);
    }
    if ($apiKey === '') {
        return chatEndpointResult(false, 0, 'API Key 不能为空', $endpointPath, $url);
    }
    if ($model === '') {
        return chatEndpointResult(false, 0, '模型 ID 不能为空', $endpointPath, $url);
    }

    $extraParams = json_decode(chatJsonText($provider['extra_params'] ?? '{}'), true);
    $extraParams = is_array($extraParams) ? $extraParams : [];
    $extraHeaders = json_decode(chatJsonText($provider['extra_headers'] ?? '{}'), true);
    $extraHeaders = is_array($extraHeaders) ? $extraHeaders : [];
    $route = ChatProviderEndpointResolver::routeType($provider);
    $multipart = false;
    $tempFile = '';

    if ($route === 'responses') {
        $body = array_merge([
            'model' => $model,
            'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'hi']]]],
            'stream' => false,
            'max_output_tokens' => 32,
        ], $extraParams);
    } elseif ($route === 'images_generations') {
        $body = array_merge([
            'model' => $model,
            'prompt' => 'test',
            'n' => 1,
            'size' => '1024x1024',
        ], $extraParams);
    } elseif ($route === 'images_edits') {
        if (!class_exists('CURLFile')) {
            return chatEndpointResult(false, 0, 'PHP CURLFile 不可用，无法测试图片编辑端点', $endpointPath, $url);
        }
        $tempFile = tempnam(sys_get_temp_dir(), 'chat-edit-probe-') ?: '';
        if ($tempFile === '') {
            return chatEndpointResult(false, 0, '无法创建临时图片用于测试编辑端点', $endpointPath, $url);
        }
        file_put_contents($tempFile, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/l3T7WQAAAABJRU5ErkJggg=='));
        $body = array_merge([
            'model' => $model,
            'prompt' => 'test',
            'image' => new CURLFile($tempFile, 'image/png', 'probe.png'),
            'n' => 1,
            'size' => '1024x1024',
        ], $extraParams);
        $multipart = true;
    } elseif ($route === 'embeddings') {
        $body = array_merge([
            'model' => $model,
            'input' => 'ping',
        ], $extraParams);
    } else {
        $body = array_merge([
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => 'hi']],
            'stream' => false,
            'max_tokens' => 32,
        ], $extraParams);
    }

    $headers = ['Authorization: Bearer ' . $apiKey, 'Accept: application/json'];
    if (!$multipart) {
        $headers[] = 'Content-Type: application/json';
    }
    foreach ($extraHeaders as $key => $value) {
        if ((string)$value !== '') {
            $headers[] = $key . ': ' . $value;
        }
    }

    $ch = curl_init($url);
    if ($ch === false) {
        if ($tempFile !== '' && is_file($tempFile)) {
            @unlink($tempFile);
        }
        return chatEndpointResult(false, 0, 'cURL 初始化失败', $endpointPath, $url);
    }
    $sslVerify = AppConfig::bool('SSL_VERIFY', true);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $multipart ? $body : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => $sslVerify,
        CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }
    if ($tempFile !== '' && is_file($tempFile)) {
        @unlink($tempFile);
    }
    if ($curlError || $response === false) {
        return chatEndpointResult(false, 0, '网络连接失败：' . ($curlError ?: 'errno=' . $curlErrno), $endpointPath, $url);
    }

    $data = json_decode((string)$response, true);
    if ($httpCode >= 200 && $httpCode < 300) {
        return chatEndpointResult(true, $httpCode, '连接成功，实际请求 URL：' . $url, $endpointPath, $url);
    }
    $detail = is_array($data) && isset($data['error']['message'])
        ? (string)$data['error']['message']
        : substr((string)$response, 0, 500);
    return chatEndpointResult(false, $httpCode, '请求失败 (HTTP ' . $httpCode . '): ' . $detail, $endpointPath, $url);
}

function chatEndpointResult(bool $ok, int $httpCode, string $message, string $endpointPath, string $url): array {
    return [
        'connectivity' => $ok,
        'status' => $ok ? 'success' : 'error',
        'http_code' => $httpCode,
        'message' => $message,
        'endpoint_path' => $endpointPath,
        'tested_url' => $url,
        'endpoint_url' => $url,
    ];
}
