<?php

require_once __DIR__ . '/../bootstrap.php';
require_once API_DIR . '/classes/Permission.php';

chatRequireMethod(['GET', 'POST']);
Permission::requireSuperAdmin();

$chatPdo = ChatDatabase::getInstance()->getPDO();
$settingsRepo = new ChatSettingsRepository($chatPdo);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        Response::success([
            'settings' => $settingsRepo->getAll(),
            'provider' => $settingsRepo->getProvider(false),
            'providers' => $settingsRepo->listProviders(false),
            'vendors' => $settingsRepo->listVendors(false),
            'usage' => chatAdminUsageSummary($chatPdo),
        ]);
        exit;
    }

    $body = chatReadJsonBody();
    $action = trim((string)($body['action'] ?? 'save'));

    if ($action === 'test') {
        $provider = is_array($body['provider'] ?? null) ? $body['provider'] : [];
        $currentProvider = $settingsRepo->getProvider(true);
        if ($currentProvider) {
            foreach (['api_key', 'base_url', 'vendor_base_url', 'endpoint_path', 'model', 'provider_type', 'extra_params', 'extra_headers'] as $key) {
                if ((!isset($provider[$key]) || $provider[$key] === '') && isset($currentProvider[$key])) {
                    $provider[$key] = $currentProvider[$key];
                }
            }
            if (!empty($currentProvider['vendor_base_url'])) {
                $provider['base_url'] = $currentProvider['vendor_base_url'];
            }
        }
        Response::success([
            'result' => chatTestProviderEndpoint($provider),
        ]);
        exit;
    }

    if ($action === 'generate_search_adapter') {
        $source = trim((string)($body['source'] ?? ''));
        if ($source === '') {
            throw new InvalidArgumentException('请粘贴搜索 API 的 curl、文档或示例响应');
        }
        if (strlen($source) > 20000) {
            throw new InvalidArgumentException('粘贴内容过长，请控制在 20000 字符以内');
        }

        $providerId = isset($body['provider_id']) ? (int)$body['provider_id'] : 0;
        $aiProvider = null;
        if ($providerId > 0) {
            $aiProvider = $settingsRepo->getProvider(true, $providerId);
        }
        if (!$aiProvider) {
            $aiProvider = $settingsRepo->getTitleRuntimeProvider();
        }
        if (!$aiProvider) {
            $aiProvider = $settingsRepo->getMemoryRuntimeProvider();
        }
        if (!$aiProvider) {
            $aiProvider = $settingsRepo->getRuntimeProvider();
        }
        if (!$aiProvider) {
            throw new InvalidArgumentException('没有可用的 AI 提供商来生成适配器');
        }

        $systemPrompt = "You are a web search API adapter generator.\nReturn strict JSON only. Do not include markdown, comments, explanations, or code fences.\n\nThe JSON must match this schema:\n{\n  \"version\": 1,\n  \"method\": \"GET|POST\",\n  \"url\": \"https://...\",\n  \"headers\": {},\n  \"query_params\": {},\n  \"json_body\": {},\n  \"auth\": {\n    \"type\": \"none|bearer|header|query|body\",\n    \"target\": \"\",\n    \"value_template\": \"{api_key}\"\n  },\n  \"results_path\": \"\",\n  \"item_paths\": {\n    \"title\": \"\",\n    \"url\": \"\",\n    \"snippet\": \"\"\n  },\n  \"notes\": \"\"\n}\n\nAllowed template variables are exactly: {query}, {count}, {api_key}.\nDo not include real API keys, tokens, secrets, or sample credentials.\nUse {api_key} wherever the provider requires authentication.\nUse {query} for the search query.\nUse {count} for the requested result count.\nOnly GET and POST are allowed.\nDo not invent executable code, regex, callbacks, functions, or scripts.\nPrefer the documented endpoint and response paths from the user's source.\nIf the source includes a JSON response example, set results_path and item_paths from that response.\nIf a field is unknown, choose the most likely safe value and explain briefly in notes.";
        $userPrompt = "Convert the following web search API documentation, curl command, sample request, or sample response into the adapter JSON schema.\n\nSource:\n<<<\n" . $source . "\n>>>";

        $client = new ChatAIClient($aiProvider);
        $result = $client->completeMessages([
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ], [
            'disable_reasoning' => true,
            'temperature' => 0,
            'max_tokens' => 1600,
            'timeout_seconds' => 60,
            'call_purpose' => 'web_search_adapter_generate',
        ]);

        if (($result['status'] ?? '') !== 'success') {
            throw new RuntimeException($result['message'] ?? '生成适配器失败');
        }

        $rawOutput = trim((string)($result['data'] ?? ''));
        $rawOutput = preg_replace('/^```(?:json)?\s*/i', '', $rawOutput) ?? $rawOutput;
        $rawOutput = preg_replace('/\s*```$/i', '', $rawOutput) ?? $rawOutput;

        $firstBrace = strpos($rawOutput, '{');
        $lastBrace = strrpos($rawOutput, '}');
        if ($firstBrace === false || $lastBrace === false || $lastBrace < $firstBrace) {
            throw new RuntimeException('模型输出不是合法 JSON 对象');
        }
        $jsonStr = substr($rawOutput, $firstBrace, $lastBrace - $firstBrace + 1);

        $adapterData = json_decode($jsonStr, true);
        if (!is_array($adapterData)) {
            throw new RuntimeException('模型输出 JSON 解析失败');
        }

        $validateResult = ChatWebSearchAdapter::validate($adapterData);
        if (($validateResult['status'] ?? '') !== 'ok') {
            throw new RuntimeException(
                ($validateResult['error'] ?? '适配器校验失败') . '（原始输出已保存到日志）'
            );
        }

        $formattedAdapter = ChatWebSearchAdapter::formatJson($validateResult['adapter']);
        Response::success([
            'adapter' => $validateResult['adapter'],
            'adapter_json' => $formattedAdapter,
        ]);
        exit;
    }

    if ($action === 'test_search_adapter') {
        $adapterJson = trim((string)($body['adapter'] ?? ''));
        if ($adapterJson === '' || $adapterJson === '{}') {
            throw new InvalidArgumentException('适配器内容为空');
        }
        $apiKey = trim((string)($body['api_key'] ?? ''));
        if ($apiKey === '') {
            $allSettings = $settingsRepo->getAll(true);
            $apiKey = trim((string)($allSettings['chat.web_search_api_key'] ?? ''));
        }
        if ($apiKey === '') {
            throw new InvalidArgumentException('缺少搜索 API Key，请在输入框填写或先保存设置');
        }
        $query = trim((string)($body['query'] ?? 'OpenAI news'));
        if ($query === '') {
            $query = 'OpenAI news';
        }
        $count = max(1, min(10, (int)($body['count'] ?? 3)));
        $timeout = max(5, min(60, (int)($body['timeout'] ?? 20)));
        $endpoint = trim((string)($body['endpoint'] ?? ''));

        $settings = [
            'chat.web_search_provider' => 'custom',
            'chat.web_search_api_key' => $apiKey,
            'chat.web_search_adapter' => $adapterJson,
            'chat.web_search_endpoint' => $endpoint,
            'chat.web_search_count' => $count,
            'chat.web_search_timeout' => $timeout,
        ];

        $executor = new ChatLocalToolExecutor();
        $result = $executor->execute(
            ['name' => 'web_search'],
            ['query' => $query, 'count' => $count],
            ['settings' => $settings]
        );

        Response::success(['result' => $result]);
        exit;
    }

    $settings = is_array($body['settings'] ?? null) ? $body['settings'] : [];
    $provider = is_array($body['provider'] ?? null) ? $body['provider'] : [];

    $savedSettings = $settingsRepo->saveSettings($settings, SessionManager::getUserId());
    $savedProvider = null;
    if (!empty($provider)) {
        $savedProvider = $settingsRepo->saveProvider($provider, SessionManager::getUserId());
    } else {
        $savedProvider = $settingsRepo->getProvider(false);
    }

    Response::success([
        'settings' => $savedSettings,
        'provider' => $savedProvider,
        'providers' => $settingsRepo->listProviders(false),
        'vendors' => $settingsRepo->listVendors(false),
        'usage' => chatAdminUsageSummary($chatPdo),
    ], '聊天配置已保存');
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_ADMIN_SETTINGS_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '聊天配置操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

function chatAdminUsageSummary(PDO $pdo): array {
    $todayStmt = $pdo->prepare("SELECT COALESCE(SUM(call_count), 0) FROM chat_usage_daily WHERE stat_date = :stat_date");
    $todayStmt->execute([':stat_date' => app_today()]);

    $totalStmt = $pdo->query("SELECT COALESCE(SUM(call_count), 0) FROM chat_usage_totals");

    $userStmt = $pdo->prepare("SELECT COUNT(DISTINCT user_id) FROM chat_usage_daily WHERE stat_date = :stat_date AND user_id IS NOT NULL");
    $userStmt->execute([':stat_date' => app_today()]);

    return [
        'today_calls' => (int)$todayStmt->fetchColumn(),
        'total_calls' => (int)$totalStmt->fetchColumn(),
        'today_users' => (int)$userStmt->fetchColumn(),
    ];
}

function chatTestProviderEndpoint(array $provider): array {
    $provider['endpoint_path'] = ChatProviderEndpointResolver::normalizeEndpointPath((string)($provider['endpoint_path'] ?? ''));
    $provider['endpoint_url'] = ChatProviderEndpointResolver::resolveUrl($provider);
    $url = (string)($provider['endpoint_url'] ?? '');
    $apiKey = trim((string)($provider['api_key'] ?? ''));
    $model = trim((string)($provider['model'] ?? ''));
    $endpointPath = (string)($provider['endpoint_path'] ?? '');
    if ($url === '') {
        return ['connectivity' => false, 'status' => 'error', 'http_code' => 0, 'message' => '厂商根地址不能为空', 'endpoint_path' => $endpointPath, 'tested_url' => $url, 'endpoint_url' => $url];
    }
    if ($apiKey === '') {
        return ['connectivity' => false, 'status' => 'error', 'http_code' => 0, 'message' => 'API Key 不能为空', 'endpoint_path' => $endpointPath, 'tested_url' => $url, 'endpoint_url' => $url];
    }
    if ($model === '') {
        return ['connectivity' => false, 'status' => 'error', 'http_code' => 0, 'message' => '模型 ID 不能为空', 'endpoint_path' => $endpointPath, 'tested_url' => $url, 'endpoint_url' => $url];
    }

    $route = ChatProviderEndpointResolver::routeType($provider);
    $body = $route === 'responses'
        ? ['model' => $model, 'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'hi']]]], 'stream' => false, 'max_output_tokens' => 32]
        : ['model' => $model, 'messages' => [['role' => 'user', 'content' => 'hi']], 'stream' => false, 'max_tokens' => 32];
    if ($route === 'embeddings') {
        $body = ['model' => $model, 'input' => 'ping'];
    } elseif ($route === 'images_generations') {
        $body = ['model' => $model, 'prompt' => 'test', 'n' => 1, 'size' => '1024x1024'];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['connectivity' => false, 'status' => 'error', 'http_code' => 0, 'message' => 'cURL 初始化失败', 'endpoint_path' => $endpointPath, 'tested_url' => $url, 'endpoint_url' => $url];
    }
    $sslVerify = AppConfig::bool('SSL_VERIFY', true);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => $sslVerify,
        CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }
    if ($curlError || $response === false) {
        return ['connectivity' => false, 'status' => 'error', 'http_code' => 0, 'message' => '网络连接失败：' . $curlError, 'endpoint_path' => $endpointPath, 'tested_url' => $url, 'endpoint_url' => $url];
    }
    if ($httpCode >= 200 && $httpCode < 300) {
        return ['connectivity' => true, 'status' => 'success', 'http_code' => $httpCode, 'message' => '连接成功，实际请求 URL：' . $url, 'endpoint_path' => $endpointPath, 'tested_url' => $url, 'endpoint_url' => $url];
    }
    $data = json_decode((string)$response, true);
    $detail = is_array($data) && isset($data['error']['message']) ? (string)$data['error']['message'] : substr((string)$response, 0, 500);
    return ['connectivity' => false, 'status' => 'error', 'http_code' => $httpCode, 'message' => '请求失败 (HTTP ' . $httpCode . '): ' . $detail, 'endpoint_path' => $endpointPath, 'tested_url' => $url, 'endpoint_url' => $url];
}
