<?php

require_once __DIR__ . '/ChatProviderEndpointResolver.php';

class ChatLocalToolExecutor implements ChatToolExecutorInterface {
    public function execute(array $tool, array $arguments, array $context = []): array {
        $name = (string)($tool['name'] ?? '');
        if ($name === 'get_current_time') {
            return $this->getCurrentTime($arguments);
        }
        if ($name === 'fetch_url') {
            return $this->fetchUrl($arguments);
        }
        if ($name === 'web_search') {
            return $this->webSearch($arguments, $context);
        }
        if ($name === 'analyze_image') {
            return $this->analyzeImage($arguments, $context);
        }
        if ($name === 'generate_image') {
            return $this->generateImage($arguments, $context);
        }
        if ($name === 'edit_image') {
            return $this->editImage($arguments, $context);
        }
        if ($name === 'propose_memory_change') {
            return $this->proposeMemoryChange($arguments, $context);
        }
        if (in_array($name, ['create_txt', 'create_markdown', 'create_html'], true)) {
            return $this->createTextFile($name, $arguments, $context);
        }
        if (in_array($name, ['create_docx', 'create_xlsx', 'create_pptx'], true)) {
            return $this->createOfficeFile($name, $arguments, $context);
        }
        return [
            'status' => 'failed',
            'type' => 'text',
            'error_code' => 'TOOL_NOT_IMPLEMENTED',
            'error' => '工具尚未实现',
            'metadata' => [],
        ];
    }

    private function getCurrentTime(array $arguments): array {
        $timezone = trim((string)($arguments['timezone'] ?? ''));
        if ($timezone === '') {
            $timezone = date_default_timezone_get() ?: 'Asia/Shanghai';
        }
        try {
            $tz = new DateTimeZone($timezone);
        } catch (Throwable $e) {
            $tz = new DateTimeZone('Asia/Shanghai');
            $timezone = 'Asia/Shanghai';
        }
        $now = new DateTimeImmutable('now', $tz);
        $weekdays = ['日', '一', '二', '三', '四', '五', '六'];
        $weekday = $weekdays[(int)$now->format('w')] ?? '';
        $content = '当前时间：' . $now->format('Y-m-d H:i:s') . ($weekday !== '' ? '，星期' . $weekday : '') . '（' . $timezone . '）';
        return [
            'status' => 'completed',
            'type' => 'text',
            'content' => $content,
            'data' => [
                'datetime' => $now->format(DateTimeInterface::ATOM),
                'date' => $now->format('Y-m-d'),
                'time' => $now->format('H:i:s'),
                'weekday' => $weekday,
                'timezone' => $timezone,
            ],
            'metadata' => [],
        ];
    }

    private function fetchUrl(array $arguments): array {
        $url = trim((string)($arguments['url'] ?? ''));
        if ($url === '') {
            return $this->failed('FETCH_URL_REQUIRED', '缺少要读取的网址');
        }
        $safe = $this->validatePublicHttpUrl($url);
        if (($safe['status'] ?? '') === 'failed') {
            return $safe;
        }
        $maxBytes = max(1024, min(5 * 1024 * 1024, (int)($arguments['max_bytes'] ?? AppConfig::int('CHAT_FETCH_URL_MAX_BYTES', 1048576))));
        $maxChars = max(500, min(20000, (int)($arguments['max_chars'] ?? AppConfig::int('CHAT_FETCH_URL_MAX_CHARS', 6000))));
        $response = $this->httpRequest('GET', $url, [], null, max(3, min(30, AppConfig::int('CHAT_FETCH_URL_TIMEOUT', 12))), $maxBytes, $safe);
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        $body = (string)($response['body'] ?? '');
        $contentType = strtolower((string)($response['content_type'] ?? ''));
        if ($body === '') {
            return $this->failed('FETCH_URL_EMPTY', '网页内容为空');
        }
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $match)) {
            $title = $this->cleanText(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if (strpos($contentType, 'html') !== false || preg_match('/<html|<body|<p[\s>]/i', $body)) {
            $text = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $body) ?? $body;
            $text = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $text) ?? $text;
            $text = preg_replace('/<[^>]+>/', ' ', $text) ?? $text;
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } else {
            $text = $body;
        }
        $text = $this->limitText($this->cleanText($text), $maxChars);
        if ($text === '') {
            return $this->failed('FETCH_URL_NO_TEXT', '未能提取可读文本');
        }
        $content = ($title !== '' ? '标题：' . $title . "\n" : '') . '网址：' . $url . "\n内容摘要：\n" . $text;
        return [
            'status' => 'completed',
            'type' => 'text',
            'content' => $content,
            'data' => [
                'url' => $url,
                'title' => $title,
                'text' => $text,
                'content_type' => $contentType,
                'http_code' => (int)($response['http_code'] ?? 0),
            ],
            'metadata' => [
                'bytes' => strlen($body),
                'truncated' => !empty($response['truncated']),
            ],
        ];
    }

    private function webSearch(array $arguments, array $context = []): array {
        $query = trim((string)($arguments['query'] ?? ''));
        if ($query === '') {
            return $this->failed('WEB_SEARCH_QUERY_REQUIRED', '缺少搜索关键词');
        }
        $count = max(1, min(10, (int)($arguments['count'] ?? $this->settingInt($context, 'chat.web_search_count', 'CHAT_WEB_SEARCH_COUNT', 5))));
        $provider = strtolower(trim($this->settingString($context, 'chat.web_search_provider', 'CHAT_WEB_SEARCH_PROVIDER', '')));
        $apiKey = trim($this->settingString($context, 'chat.web_search_api_key', 'CHAT_WEB_SEARCH_API_KEY', ''));
        $endpoint = trim($this->settingString($context, 'chat.web_search_endpoint', 'CHAT_WEB_SEARCH_ENDPOINT', ''));
        $timeout = max(5, min(60, $this->settingInt($context, 'chat.web_search_timeout', 'CHAT_WEB_SEARCH_TIMEOUT', 20)));
        $adapterJson = trim($this->settingString($context, 'chat.web_search_adapter', 'CHAT_WEB_SEARCH_ADAPTER', ''));
        if ($provider === '' || $apiKey === '') {
            return $this->failed('WEB_SEARCH_NOT_CONFIGURED', '联网搜索未配置，请设置 CHAT_WEB_SEARCH_PROVIDER 和 CHAT_WEB_SEARCH_API_KEY');
        }
        if ($provider === 'brave') {
            return $this->searchBrave($query, $count, $apiKey, $timeout, $endpoint);
        }
        if ($provider === 'tavily') {
            return $this->searchTavily($query, $count, $apiKey, $timeout, $endpoint);
        }
        if ($provider === 'serper') {
            return $this->searchSerper($query, $count, $apiKey, $timeout, $endpoint);
        }
        if ($provider === 'bocha') {
            return $this->searchBocha($query, $count, $apiKey, $timeout, $endpoint);
        }
        if ($provider === 'custom') {
            if (ChatWebSearchAdapter::isEmpty($adapterJson)) {
                return $this->searchCustom($query, $count, $apiKey, $timeout, $endpoint);
            }
            return $this->searchWithAdapter($adapterJson, $query, $count, $apiKey, $endpoint, $timeout);
        }
        return $this->failed('WEB_SEARCH_PROVIDER_UNSUPPORTED', '不支持的搜索提供商：' . $provider);
    }

    private function generateImage(array $arguments, array $context = []): array {
        $prompt = trim((string)($arguments['prompt'] ?? ''));
        if ($prompt === '') {
            return $this->failed('IMAGE_PROMPT_REQUIRED', 'Missing image prompt.');
        }
        $settings = is_array($context['settings'] ?? null) ? $context['settings'] : [];
        if (empty($settings['chat.image_tool_enabled'])) {
            return $this->failed('IMAGE_TOOL_DISABLED', 'Image generation tool is disabled in admin settings.');
        }
        $base = $this->imageToolContext($context);
        if (($base['status'] ?? '') !== 'ok') {
            return $this->failed((string)$base['error_code'], (string)$base['error']);
        }
        $sourceAsset = null;
        $sourceId = max(0, (int)($arguments['source_image_id'] ?? 0));
        if ($sourceId > 0) {
            $sourceAsset = $base['storage']->findAssetForUser($sourceId, (int)$base['user_id']);
            if (!is_array($sourceAsset) || (int)($sourceAsset['conversation_id'] ?? 0) !== (int)$base['conversation_id']) {
                return $this->failed('IMAGE_SOURCE_NOT_FOUND', 'Referenced image was not found in the current conversation.');
            }
        } else {
            $referenceImageIds = is_array($context['current_reference_image_asset_ids'] ?? null)
                ? array_values(array_filter(array_map('intval', $context['current_reference_image_asset_ids']), static fn(int $id): bool => $id > 0))
                : [];
            if (count($referenceImageIds) === 1) {
                $sourceAsset = $base['storage']->findAssetForUser((int)$referenceImageIds[0], (int)$base['user_id']);
                if (!is_array($sourceAsset) || (int)($sourceAsset['conversation_id'] ?? 0) !== (int)$base['conversation_id']) {
                    return $this->failed('IMAGE_SOURCE_NOT_FOUND', 'Referenced image was not found in the current conversation.');
                }
            } elseif (count($referenceImageIds) > 1) {
                return $this->failed('IMAGE_SOURCE_AMBIGUOUS', 'Multiple referenced images were found. Please specify which image should be used as the reference.');
            } else {
                $currentImageIds = is_array($context['current_image_asset_ids'] ?? null)
                    ? array_values(array_filter(array_map('intval', $context['current_image_asset_ids']), static fn(int $id): bool => $id > 0))
                    : [];
                if (count($currentImageIds) === 1) {
                    $sourceAsset = $base['storage']->findAssetForUser((int)$currentImageIds[0], (int)$base['user_id']);
                    if (!is_array($sourceAsset) || (int)($sourceAsset['conversation_id'] ?? 0) !== (int)$base['conversation_id']) {
                        return $this->failed('IMAGE_SOURCE_NOT_FOUND', 'Uploaded image was not found in the current conversation.');
                    }
                } elseif (count($currentImageIds) > 1) {
                    return $this->failed('IMAGE_SOURCE_AMBIGUOUS', 'Multiple current images were found. Please specify which image should be used as the reference.');
                }
            }
        }
        $providerId = $sourceAsset !== null
            ? $this->imageReferenceProviderId($settings)
            : (int)($settings['chat.image_tool_generate_provider_id'] ?? 0);
        if ($providerId <= 0) {
            return $this->failed('IMAGE_PROVIDER_NOT_CONFIGURED', $sourceAsset !== null ? 'Reference image provider is not configured.' : 'Image generation provider is not configured.');
        }
        $settingsRepo = new ChatSettingsRepository($base['pdo']);
        $provider = $settingsRepo->getRuntimeProvider($providerId, (int)$base['user_id']);
        if ($provider === null) {
            return $this->failed('IMAGE_PROVIDER_UNAVAILABLE', 'Configured image generation provider is unavailable for this user.');
        }
        $maxCount = max(1, min(8, (int)($settings['chat.image_tool_max_count'] ?? 1)));
        $options = $this->imageToolOptions($arguments, $settings, $context, $maxCount);
        $service = new ChatImageGenerationService($base['pdo'], $base['storage']);
        $requestOptions = [
            'size' => $options['size'],
            'quality' => $options['quality'],
            'n' => $options['n'],
            'max_count' => $maxCount,
            'timeout_seconds' => max(30, min(1800, (int)($settings['chat.image_tool_timeout_seconds'] ?? 120))),
            'source' => $sourceAsset !== null ? 'agent_image_reference' : 'agent_image_tool',
            'tool_name' => 'generate_image',
            'agent_run_id' => (string)($context['agent_run_id'] ?? ''),
            'tool_run_id' => (int)($context['tool_run_id'] ?? 0),
            'source_asset_id' => is_array($sourceAsset) ? (int)($sourceAsset['id'] ?? 0) : 0,
            'asset_metadata' => [
                'tool_name' => 'generate_image',
                'provider_id' => $providerId,
                'source_asset_id' => is_array($sourceAsset) ? (int)($sourceAsset['id'] ?? 0) : 0,
                'prompt_prepared_by_main_model' => true,
                'option_policy' => $options['policy'],
                'reference_mode' => $sourceAsset !== null ? ($this->imageEditUsesGenerateProvider($settings) ? 'generate_provider_reference' : 'separate_reference_provider') : '',
            ],
        ];
        if ($sourceAsset !== null && ChatProviderEndpointResolver::routeType($provider) === 'images_edits') {
            return $service->edit($provider, (int)$base['user_id'], (int)$base['conversation_id'], (int)$base['assistant_message_id'], $sourceAsset, $prompt, $requestOptions);
        }
        return $service->generate($provider, (int)$base['user_id'], (int)$base['conversation_id'], (int)$base['assistant_message_id'], $prompt, $requestOptions, is_array($sourceAsset) ? $sourceAsset : null);
    }

    private function analyzeImage(array $arguments, array $context = []): array {
        $question = trim((string)($arguments['question'] ?? ''));
        if ($question === '') {
            $question = trim((string)($context['user_content'] ?? ''));
        }
        if ($question === '') {
            $question = 'Describe the referenced image and answer the user question based only on visible details.';
        }
        $settings = is_array($context['settings'] ?? null) ? $context['settings'] : [];
        if (empty($settings['chat.image_tool_enabled'])) {
            return $this->failed('IMAGE_TOOL_DISABLED', 'Image analysis tool is disabled in admin settings.');
        }
        $providerId = (int)($settings['chat.image_tool_analyze_provider_id'] ?? 0);
        if ($providerId <= 0) {
            return $this->failed('IMAGE_ANALYSIS_PROVIDER_NOT_CONFIGURED', 'Image analysis provider is not configured.');
        }
        $base = $this->imageToolContext($context);
        if (($base['status'] ?? '') !== 'ok') {
            return $this->failed((string)$base['error_code'], (string)$base['error']);
        }
        $asset = $this->resolveImageAssetForTool($arguments, $context, $base, 'analyze');
        if (($asset['status'] ?? '') === 'failed') {
            return $asset;
        }

        $settingsRepo = new ChatSettingsRepository($base['pdo']);
        $provider = $settingsRepo->getRuntimeProvider($providerId, (int)$base['user_id']);
        if ($provider === null) {
            return $this->failed('IMAGE_ANALYSIS_PROVIDER_UNAVAILABLE', 'Configured image analysis provider is unavailable for this user.');
        }
        $route = ChatProviderEndpointResolver::routeType($provider);
        $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
        if (!in_array($route, ['chat_completions', 'responses'], true) || empty($caps['input']['image'])) {
            return $this->failed('IMAGE_ANALYSIS_PROVIDER_UNSUPPORTED', 'Configured image analysis provider must support image input through chat/completions or responses.');
        }

        try {
            $attachment = $base['storage']->modelAttachmentFromAsset($asset);
        } catch (Throwable $e) {
            return $this->failed('IMAGE_SOURCE_UNAVAILABLE', $e->getMessage());
        }
        $messages = [
            [
                'role' => 'system',
                'content' => 'You are an image analysis tool. Answer the question using only visible details from the attached image. If the image is ambiguous, say what is uncertain. Do not create or edit images.',
            ],
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => $question],
                    ['type' => 'image_url', 'image_url' => ['url' => (string)$attachment['data_url']]],
                ],
            ],
        ];
        $client = new ChatAIClient($provider);
        $result = $client->completeMessages($messages, [
            'disable_reasoning' => true,
            'timeout_seconds' => max(30, min(180, (int)($settings['chat.image_tool_timeout_seconds'] ?? 120))),
            'call_purpose' => 'agent_image_analysis',
        ]);
        if (($result['status'] ?? '') !== 'success') {
            return $this->failed('IMAGE_ANALYSIS_FAILED', (string)($result['message'] ?? 'Image analysis failed.'));
        }
        $answer = trim((string)($result['data'] ?? ''));
        if ($answer === '') {
            return $this->failed('IMAGE_ANALYSIS_EMPTY', 'Image analysis provider returned an empty response.');
        }
        return [
            'status' => 'completed',
            'type' => 'text',
            'content' => 'Image analysis for image_id=' . (int)$asset['id'] . ":\n" . $answer,
            'data' => [
                'asset_id' => (int)$asset['id'],
                'question' => $question,
                'answer' => $answer,
            ],
            'metadata' => [
                'provider_id' => $providerId,
                'route' => $route,
                'source_asset_id' => (int)$asset['id'],
            ],
        ];
    }

    private function editImage(array $arguments, array $context = []): array {
        $instruction = trim((string)($arguments['instruction'] ?? ''));
        if ($instruction === '') {
            return $this->failed('IMAGE_EDIT_INSTRUCTION_REQUIRED', 'Missing image edit instruction.');
        }
        $settings = is_array($context['settings'] ?? null) ? $context['settings'] : [];
        if (empty($settings['chat.image_tool_enabled'])) {
            return $this->failed('IMAGE_TOOL_DISABLED', 'Image editing tool is disabled in admin settings.');
        }
        $referenceMode = $this->imageEditUsesGenerateProvider($settings);
        $providerId = $referenceMode
            ? (int)($settings['chat.image_tool_generate_provider_id'] ?? 0)
            : (int)($settings['chat.image_tool_edit_provider_id'] ?? 0);
        if ($providerId <= 0) {
            return $this->failed('IMAGE_EDIT_PROVIDER_NOT_CONFIGURED', $referenceMode ? 'Image generation provider is not configured for reference-image edits.' : 'Image editing provider is not configured.');
        }
        $base = $this->imageToolContext($context);
        if (($base['status'] ?? '') !== 'ok') {
            return $this->failed((string)$base['error_code'], (string)$base['error']);
        }
        $sourceId = max(0, (int)($arguments['source_image_id'] ?? 0));
        if ($sourceId > 0) {
            $asset = $base['storage']->findAssetForUser($sourceId, (int)$base['user_id']);
        } else {
            $referenceImageIds = is_array($context['current_reference_image_asset_ids'] ?? null)
                ? array_values(array_filter(array_map('intval', $context['current_reference_image_asset_ids']), static fn(int $id): bool => $id > 0))
                : [];
            if (count($referenceImageIds) === 1) {
                $asset = $base['storage']->findAssetForUser((int)$referenceImageIds[0], (int)$base['user_id']);
            } elseif (count($referenceImageIds) > 1) {
                return $this->failed('IMAGE_SOURCE_AMBIGUOUS', 'Multiple referenced images were found. Please specify which image should be edited.');
            } else {
                $currentImageIds = is_array($context['current_image_asset_ids'] ?? null)
                    ? array_values(array_filter(array_map('intval', $context['current_image_asset_ids']), static fn(int $id): bool => $id > 0))
                    : [];
                if (!empty($currentImageIds)) {
                    $asset = $base['storage']->findAssetForUser((int)$currentImageIds[0], (int)$base['user_id']);
                } else {
                    $recent = $base['storage']->findRecentAssetsForConversation((int)$base['user_id'], (int)$base['conversation_id'], 1);
                    $asset = $recent[0] ?? null;
                }
            }
        }
        if (!is_array($asset) || (int)($asset['conversation_id'] ?? 0) !== (int)$base['conversation_id']) {
            return $this->failed('IMAGE_SOURCE_NOT_FOUND', 'No editable image was found in the current conversation.');
        }
        $settingsRepo = new ChatSettingsRepository($base['pdo']);
        $provider = $settingsRepo->getRuntimeProvider($providerId, (int)$base['user_id']);
        if ($provider === null) {
            return $this->failed('IMAGE_EDIT_PROVIDER_UNAVAILABLE', 'Configured image editing provider is unavailable for this user.');
        }
        $maxCount = max(1, min(8, (int)($settings['chat.image_tool_max_count'] ?? 1)));
        $options = $this->imageToolOptions($arguments, $settings, $context, $maxCount);
        $service = new ChatImageGenerationService($base['pdo'], $base['storage']);
        if ($referenceMode) {
            $requestOptions = [
                'size' => $options['size'],
                'quality' => $options['quality'],
                'n' => $options['n'],
                'max_count' => $maxCount,
                'timeout_seconds' => max(30, min(1800, (int)($settings['chat.image_tool_timeout_seconds'] ?? 120))),
                'source' => 'agent_image_edit',
                'tool_name' => 'edit_image',
                'agent_run_id' => (string)($context['agent_run_id'] ?? ''),
                'tool_run_id' => (int)($context['tool_run_id'] ?? 0),
                'source_asset_id' => (int)$asset['id'],
                'asset_metadata' => [
                    'tool_name' => 'edit_image',
                    'provider_id' => $providerId,
                    'parent_asset_id' => (int)$asset['id'],
                    'source_asset_id' => (int)$asset['id'],
                    'instruction_prepared_by_main_model' => true,
                    'option_policy' => $options['policy'],
                    'reference_mode' => 'generate_provider_reference',
                ],
            ];
            if (ChatProviderEndpointResolver::routeType($provider) === 'images_edits') {
                return $service->edit($provider, (int)$base['user_id'], (int)$base['conversation_id'], (int)$base['assistant_message_id'], $asset, $instruction, $requestOptions);
            }
            return $service->generate($provider, (int)$base['user_id'], (int)$base['conversation_id'], (int)$base['assistant_message_id'], $instruction, $requestOptions, $asset);
        }
        return $service->edit($provider, (int)$base['user_id'], (int)$base['conversation_id'], (int)$base['assistant_message_id'], $asset, $instruction, [
            'size' => $options['size'],
            'quality' => $options['quality'],
            'n' => $options['n'],
            'max_count' => $maxCount,
            'timeout_seconds' => max(30, min(1800, (int)($settings['chat.image_tool_timeout_seconds'] ?? 120))),
            'source' => 'agent_image_edit',
            'tool_name' => 'edit_image',
            'agent_run_id' => (string)($context['agent_run_id'] ?? ''),
            'tool_run_id' => (int)($context['tool_run_id'] ?? 0),
            'asset_metadata' => [
                'tool_name' => 'edit_image',
                'provider_id' => $providerId,
                'parent_asset_id' => (int)$asset['id'],
                'instruction_prepared_by_main_model' => true,
                'option_policy' => $options['policy'],
                'reference_mode' => $this->imageEditUsesGenerateProvider($settings) ? 'generate_provider_reference' : 'edit_provider',
            ],
        ]);
    }

    private function imageEditUsesGenerateProvider(array $settings): bool {
        return trim((string)($settings['chat.image_tool_edit_provider_mode'] ?? 'generate')) === 'generate';
    }

    private function imageReferenceProviderId(array $settings): int {
        return $this->imageEditUsesGenerateProvider($settings)
            ? (int)($settings['chat.image_tool_generate_provider_id'] ?? 0)
            : (int)($settings['chat.image_tool_edit_provider_id'] ?? 0);
    }

    private function resolveImageAssetForTool(array $arguments, array $context, array $base, string $purpose): array {
        $sourceId = max(0, (int)($arguments['source_image_id'] ?? 0));
        if ($sourceId > 0) {
            $asset = $base['storage']->findAssetForUser($sourceId, (int)$base['user_id']);
            if (is_array($asset) && (int)($asset['conversation_id'] ?? 0) === (int)$base['conversation_id']) {
                return $asset;
            }
            return $this->failed('IMAGE_SOURCE_NOT_FOUND', 'Referenced image was not found in the current conversation.');
        }

        $referenceImageIds = is_array($context['current_reference_image_asset_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $context['current_reference_image_asset_ids']), static fn(int $id): bool => $id > 0))
            : [];
        if (count($referenceImageIds) === 1) {
            $asset = $base['storage']->findAssetForUser((int)$referenceImageIds[0], (int)$base['user_id']);
            if (is_array($asset) && (int)($asset['conversation_id'] ?? 0) === (int)$base['conversation_id']) {
                return $asset;
            }
            return $this->failed('IMAGE_SOURCE_NOT_FOUND', 'Referenced image was not found in the current conversation.');
        }
        if (count($referenceImageIds) > 1) {
            return $this->failed('IMAGE_SOURCE_AMBIGUOUS', 'Multiple referenced images were found. Please specify which image should be ' . ($purpose === 'analyze' ? 'analyzed.' : 'used.'));
        }

        $currentImageIds = is_array($context['current_image_asset_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $context['current_image_asset_ids']), static fn(int $id): bool => $id > 0))
            : [];
        if (count($currentImageIds) === 1) {
            $asset = $base['storage']->findAssetForUser((int)$currentImageIds[0], (int)$base['user_id']);
            if (is_array($asset) && (int)($asset['conversation_id'] ?? 0) === (int)$base['conversation_id']) {
                return $asset;
            }
            return $this->failed('IMAGE_SOURCE_NOT_FOUND', 'Uploaded image was not found in the current conversation.');
        }
        if (count($currentImageIds) > 1) {
            return $this->failed('IMAGE_SOURCE_AMBIGUOUS', 'Multiple current images were found. Please specify which image should be ' . ($purpose === 'analyze' ? 'analyzed.' : 'used.'));
        }

        $recent = $base['storage']->findRecentAssetsForConversation((int)$base['user_id'], (int)$base['conversation_id'], 1);
        if (is_array($recent[0] ?? null)) {
            return $recent[0];
        }
        return $this->failed('IMAGE_SOURCE_NOT_FOUND', 'No image was found in the current conversation.');
    }

    private function imageToolOptions(array $arguments, array $settings, array $context, int $maxCount): array {
        $userText = trim((string)($context['user_content'] ?? ''));
        $defaultSize = trim((string)($settings['chat.image_tool_default_size'] ?? '1024x1024'));
        if ($defaultSize === '') {
            $defaultSize = '1024x1024';
        }
        $defaultQuality = trim((string)($settings['chat.image_tool_default_quality'] ?? 'standard'));
        if ($defaultQuality === '') {
            $defaultQuality = 'standard';
        }
        $sizeExplicit = $this->imageUserMentionedSize($userText);
        $qualityExplicit = $this->imageUserMentionedQuality($userText);
        $countExplicit = $this->imageUserMentionedCount($userText);
        return [
            'size' => $sizeExplicit ? trim((string)($arguments['size'] ?? $defaultSize)) : $defaultSize,
            'quality' => $qualityExplicit ? trim((string)($arguments['quality'] ?? $defaultQuality)) : $defaultQuality,
            'n' => $countExplicit ? max(1, min($maxCount, (int)($arguments['n'] ?? 1))) : 1,
            'policy' => [
                'size_explicit' => $sizeExplicit,
                'quality_explicit' => $qualityExplicit,
                'count_explicit' => $countExplicit,
                'defaulted_unmentioned_options' => true,
            ],
        ];
    }

    private function imageUserMentionedSize(string $text): bool {
        return $text !== '' && (bool)preg_match('/(\d{2,5}\s*[x×*]\s*\d{2,5}|\d+\s*[:：]\s*\d+|比例|尺寸|分辨率|横图|竖图|横版|竖版|方图|方形|宽屏|长图|aspect|ratio|size|resolution|landscape|portrait|square)/iu', $text);
    }

    private function imageUserMentionedCount(string $text): bool {
        return $text !== '' && (bool)preg_match('/(\d+|一|二|两|三|四|五|六|七|八|九|十)\s*(张|幅|个|版|组)|\bn\s*[=:]\s*\d+/iu', $text);
    }

    private function imageUserMentionedQuality(string $text): bool {
        return $text !== '' && (bool)preg_match('/(高清|超清|高质量|低质量|清晰度|画质|quality|\bhd\b|\bstandard\b|\blow\b|\bmedium\b|\bhigh\b)/iu', $text);
    }

    private function imageToolContext(array $context): array {
        $userId = (int)($context['user_id'] ?? 0);
        $conversationId = (int)($context['conversation_id'] ?? 0);
        $assistantMessageId = (int)($context['assistant_message_id'] ?? 0);
        if ($userId <= 0 || $conversationId <= 0 || $assistantMessageId <= 0) {
            return ['status' => 'failed', 'error_code' => 'IMAGE_TOOL_CONTEXT_REQUIRED', 'error' => 'Missing image tool conversation context.'];
        }
        $pdo = ChatDatabase::getInstance()->getPDO();
        return [
            'status' => 'ok',
            'pdo' => $pdo,
            'storage' => new ChatImageStorageService($pdo),
            'user_id' => $userId,
            'conversation_id' => $conversationId,
            'assistant_message_id' => $assistantMessageId,
        ];
    }

    private function proposeMemoryChange(array $arguments, array $context = []): array {
        $settings = is_array($context['settings'] ?? null) ? $context['settings'] : [];
        if (empty($settings['chat.memory_v2_enabled']) || empty($settings['chat.memory_v2_write_enabled'])) {
            return $this->failed('MEMORY_V2_WRITE_DISABLED', 'Memory V2 write path is disabled.');
        }
        $userId = (int)($context['user_id'] ?? 0);
        if ($userId <= 0) {
            return $this->failed('MEMORY_CONTEXT_REQUIRED', 'Missing user context for memory suggestion.');
        }
        $action = ChatMemoryV2SuggestionRepository::normalizeAction((string)($arguments['action'] ?? 'create'));
        $content = trim((string)($arguments['content'] ?? ''));
        $reason = trim((string)($arguments['reason'] ?? ''));
        if ($content === '' && $action !== 'archive') {
            return $this->failed('MEMORY_CONTENT_REQUIRED', 'Missing proposed memory content.');
        }
        if ($reason === '') {
            $reason = 'Proposed by the Agent during conversation.';
        }

        try {
            $pdo = ChatMemoryV2Database::getInstance()->getPDO();
            $suggestions = new ChatMemoryV2SuggestionRepository($pdo);
            $store = new ChatMemoryV2Store($pdo);
            $changeLog = new ChatMemoryV2ChangeLogRepository($pdo);
            $settingsRepo = new ChatSettingsRepository(ChatDatabase::getInstance()->getPDO());
            $targetMemoryId = max(0, (int)($arguments['target_memory_id'] ?? 0));
            $relatedMemoryIds = is_array($arguments['related_memory_ids'] ?? null)
                ? array_values(array_filter(array_map('intval', $arguments['related_memory_ids']), static fn(int $id): bool => $id > 0))
                : [];
            $review = new ChatMemoryV2SemanticReviewService($store, $suggestions, $changeLog, $settingsRepo);
            $result = $review->review($userId, $content, [
                'action' => $action,
                'target_memory_id' => $targetMemoryId,
                'related_memory_ids' => $relatedMemoryIds,
                'kind' => (string)($arguments['kind'] ?? ''),
                'confidence' => (float)($arguments['confidence'] ?? ($settings['chat.memory_v2_review_threshold'] ?? 0.5)),
                'reason' => $reason,
                'source' => 'agent_tool',
                'model' => (string)($context['provider']['model'] ?? ''),
                'metadata' => [
                    'conversation_id' => (int)($context['conversation_id'] ?? 0),
                    'assistant_message_id' => (int)($context['assistant_message_id'] ?? 0),
                    'agent_run_id' => (string)($context['agent_run_id'] ?? ''),
                    'tool_run_id' => (int)($context['tool_run_id'] ?? 0),
                    'original_arguments' => $arguments,
                ],
            ]);
            $suggestion = is_array($result['suggestion'] ?? null) ? $result['suggestion'] : [];
            $apply = is_array($result['applied'] ?? null) ? $result['applied'] : [];
            $applyStatus = (string)($apply['status'] ?? 'pending_review');
            $memoryId = (int)($apply['memory_id'] ?? 0);
            $suggestionId = (int)($suggestion['id'] ?? 0);
            if ($applyStatus === 'applied') {
                $contentText = 'Memory change applied: suggestion #' . $suggestionId . ' -> memory #' . $memoryId . '.';
            } elseif ($applyStatus === 'skipped') {
                $contentText = 'Memory change suggestion skipped: #' . $suggestionId . ' (' . (string)($apply['code'] ?? 'skipped') . ').';
            } else {
                $contentText = 'Memory change suggestion pending review: #' . $suggestionId . ' (' . $action . ').';
            }
            return [
                'status' => 'completed',
                'type' => 'json',
                'content' => $contentText,
                'data' => [
                    'suggestion_id' => $suggestionId,
                    'action' => $action,
                    'status' => $applyStatus,
                    'target_memory_id' => $targetMemoryId,
                    'memory_id' => $memoryId,
                    'apply' => $apply,
                    'review' => $result,
                ],
                'metadata' => [],
            ];
        } catch (Throwable $e) {
            return $this->failed('MEMORY_SUGGESTION_FAILED', $e->getMessage());
        }
    }

    private function createTextFile(string $toolName, array $arguments, array $context = []): array {
        $content = (string)($arguments['content'] ?? '');
        if (trim($content) === '') {
            return $this->failed('FILE_CONTENT_REQUIRED', '缺少文件内容');
        }
        $userId = (int)($context['user_id'] ?? 0);
        $conversationId = (int)($context['conversation_id'] ?? 0);
        $assistantMessageId = (int)($context['assistant_message_id'] ?? 0);
        if ($userId <= 0 || $conversationId <= 0 || $assistantMessageId <= 0) {
            return $this->failed('FILE_CONTEXT_REQUIRED', '缺少生成文件上下文');
        }
        $type = $toolName === 'create_html' ? 'html' : ($toolName === 'create_markdown' ? 'md' : 'txt');
        $filename = trim((string)($arguments['filename'] ?? ''));
        try {
            $pdo = ChatDatabase::getInstance()->getPDO();
            $repo = new ChatGeneratedFileRepository($pdo);
            $storage = new ChatGeneratedFileStorageService($repo);
            $file = $storage->storeTextFile($userId, $conversationId, $assistantMessageId, $type, $filename, $content, [
                'source' => 'tool',
                'tool_name' => $toolName,
                'agent_run_id' => (string)($context['agent_run_id'] ?? ''),
                'tool_run_id' => (int)($context['tool_run_id'] ?? 0),
            ]);
            return [
                'status' => 'completed',
                'type' => 'file',
                'content' => '已生成文件：' . ($file['name'] ?? 'file'),
                'data' => [
                    'file' => $file,
                    'files' => [$file],
                ],
                'metadata' => [],
            ];
        } catch (Throwable $e) {
            return $this->failed('FILE_CREATE_FAILED', $e->getMessage());
        }
    }

    private function createOfficeFile(string $toolName, array $arguments, array $context = []): array {
        $content = (string)($arguments['content'] ?? '');
        if (trim($content) === '') {
            return $this->failed('FILE_CONTENT_REQUIRED', 'missing file content');
        }
        $userId = (int)($context['user_id'] ?? 0);
        $conversationId = (int)($context['conversation_id'] ?? 0);
        $assistantMessageId = (int)($context['assistant_message_id'] ?? 0);
        if ($userId <= 0 || $conversationId <= 0 || $assistantMessageId <= 0) {
            return $this->failed('FILE_CONTEXT_REQUIRED', 'missing file generation context');
        }

        $type = $toolName === 'create_docx' ? 'docx' : ($toolName === 'create_xlsx' ? 'xlsx' : 'pptx');
        $filename = trim((string)($arguments['filename'] ?? ''));
        try {
            $tree = $this->parseJsonTreeContent($content);
            if ($type === 'docx') {
                $binary = (new ChatDocxBuilder())->build($tree);
            } elseif ($type === 'xlsx') {
                $binary = (new ChatXlsxBuilder())->build($tree);
            } else {
                $binary = (new ChatPptxBuilder())->build($tree);
            }

            $pdo = ChatDatabase::getInstance()->getPDO();
            $repo = new ChatGeneratedFileRepository($pdo);
            $storage = new ChatGeneratedFileStorageService($repo);
            $file = $storage->storeTextFile($userId, $conversationId, $assistantMessageId, $type, $filename, $binary, [
                'source' => 'tool',
                'tool_name' => $toolName,
                'agent_run_id' => (string)($context['agent_run_id'] ?? ''),
                'tool_run_id' => (int)($context['tool_run_id'] ?? 0),
            ]);
            return [
                'status' => 'completed',
                'type' => 'file',
                'content' => 'Generated file: ' . ($file['name'] ?? 'file'),
                'data' => [
                    'file' => $file,
                    'files' => [$file],
                ],
                'metadata' => [
                    'file_type' => $type,
                    'bytes' => strlen($binary),
                ],
            ];
        } catch (Throwable $e) {
            return $this->failed('FILE_CREATE_FAILED', $e->getMessage());
        }
    }

    private function parseJsonTreeContent(string $content): array {
        $text = trim($content);
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text) ?? $text;
        $text = preg_replace('/\s*```$/', '', $text) ?? $text;
        if (preg_match('/<file\b[^>]*>(.*?)<\/file>/is', $text, $match)) {
            $text = trim($match[1]);
        }
        $firstBrace = strpos($text, '{');
        $lastBrace = strrpos($text, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $text = substr($text, $firstBrace, $lastBrace - $firstBrace + 1);
        }
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('file content must be valid JSON');
        }
        return $decoded;
    }

    private function searchBrave(string $query, int $count, string $apiKey, int $timeout, string $endpoint): array {
        $endpoint = $endpoint !== '' ? $endpoint : 'https://api.search.brave.com/res/v1/web/search';
        $url = $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . http_build_query(['q' => $query, 'count' => $count, 'search_lang' => 'zh-hans']);
        $response = $this->httpRequest('GET', $url, ['X-Subscription-Token: ' . $apiKey, 'Accept: application/json'], null, $timeout, 1048576);
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        $json = json_decode((string)($response['body'] ?? ''), true);
        $items = [];
        foreach ((array)($json['web']['results'] ?? []) as $item) {
            $items[] = $this->searchItem($item['title'] ?? '', $item['url'] ?? '', $item['description'] ?? '');
            if (count($items) >= $count) {
                break;
            }
        }
        return $this->searchResult($query, $items, 'brave');
    }

    private function searchTavily(string $query, int $count, string $apiKey, int $timeout, string $endpoint): array {
        $endpoint = $endpoint !== '' ? $endpoint : 'https://api.tavily.com/search';
        $payload = json_encode(['api_key' => $apiKey, 'query' => $query, 'max_results' => $count, 'search_depth' => 'basic'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = $this->httpRequest('POST', $endpoint, ['Content-Type: application/json'], $payload, $timeout, 1048576);
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        $json = json_decode((string)($response['body'] ?? ''), true);
        $items = [];
        foreach ((array)($json['results'] ?? []) as $item) {
            $items[] = $this->searchItem($item['title'] ?? '', $item['url'] ?? '', $item['content'] ?? '');
            if (count($items) >= $count) {
                break;
            }
        }
        return $this->searchResult($query, $items, 'tavily');
    }

    private function searchSerper(string $query, int $count, string $apiKey, int $timeout, string $endpoint): array {
        $endpoint = $endpoint !== '' ? $endpoint : 'https://google.serper.dev/search';
        $payload = json_encode(['q' => $query, 'num' => $count], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = $this->httpRequest('POST', $endpoint, ['Content-Type: application/json', 'X-API-KEY: ' . $apiKey], $payload, $timeout, 1048576);
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        $json = json_decode((string)($response['body'] ?? ''), true);
        $items = [];
        foreach ((array)($json['organic'] ?? []) as $item) {
            $items[] = $this->searchItem($item['title'] ?? '', $item['link'] ?? '', $item['snippet'] ?? '');
            if (count($items) >= $count) {
                break;
            }
        }
        return $this->searchResult($query, $items, 'serper');
    }

    private function searchBocha(string $query, int $count, string $apiKey, int $timeout, string $endpoint): array {
        $endpoint = $endpoint !== '' ? $endpoint : 'https://api.bocha.cn/v1/web-search';
        $payload = json_encode([
            'query' => $query,
            'count' => $count,
            'summary' => true,
            'freshness' => 'noLimit',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = $this->httpRequest('POST', $endpoint, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ], $payload, $timeout, 1048576);
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        $json = json_decode((string)($response['body'] ?? ''), true);
        if (!is_array($json)) {
            return $this->failed('WEB_SEARCH_PARSE_FAILED', '搜索响应不是合法 JSON');
        }
        $apiCode = $json['code'] ?? null;
        if ($apiCode !== null && (int)$apiCode !== 200 && (int)$apiCode !== 0) {
            $msg = (string)($json['msg'] ?? ($json['message'] ?? ('搜索 API 错误码：' . $apiCode)));
            return $this->failed('WEB_SEARCH_API_ERROR', $msg);
        }
        $data = is_array($json['data'] ?? null) ? $json['data'] : $json;
        $valueList = (array)($data['webPages']['value'] ?? ($data['value'] ?? []));
        $items = [];
        foreach ($valueList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = (string)($item['name'] ?? ($item['title'] ?? ''));
            $url = (string)($item['url'] ?? ($item['link'] ?? ''));
            $snippet = (string)($item['summary'] ?? ($item['snippet'] ?? ($item['description'] ?? '')));
            $items[] = $this->searchItem($title, $url, $snippet);
            if (count($items) >= $count) {
                break;
            }
        }
        return $this->searchResult($query, $items, 'bocha');
    }

    private function searchWithAdapter(string $adapterJson, string $query, int $count, string $apiKey, string $endpointOverride, int $timeout): array {
        $decodeResult = ChatWebSearchAdapter::decode($adapterJson);
        if (($decodeResult['status'] ?? '') !== 'ok') {
            return $this->failed(
                $decodeResult['error_code'] ?? 'WEB_SEARCH_ADAPTER_INVALID',
                $decodeResult['error'] ?? '搜索适配器无效'
            );
        }
        $adapter = $decodeResult['adapter'] ?? [];

        $request = ChatWebSearchAdapter::buildRequest($adapter, $query, $count, $apiKey, $endpointOverride);
        if (($request['status'] ?? '') !== 'ok') {
            return $this->failed(
                $request['error_code'] ?? 'WEB_SEARCH_ADAPTER_INVALID',
                $request['error'] ?? '构造搜索请求失败'
            );
        }

        $url = $request['url'];
        $safe = $this->validatePublicHttpUrl($url);
        if (($safe['status'] ?? '') === 'failed') {
            return $safe;
        }

        $response = $this->httpRequest(
            $request['method'],
            $url,
            $request['headers'],
            $request['payload'],
            $timeout,
            1048576,
            $safe
        );
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }

        $json = json_decode((string)($response['body'] ?? ''), true);
        if (!is_array($json)) {
            return $this->failed('WEB_SEARCH_PARSE_FAILED', '搜索响应不是合法 JSON');
        }

        $extractResult = ChatWebSearchAdapter::extractItems($adapter, $json, $count);
        if (($extractResult['status'] ?? '') !== 'ok') {
            return $this->failed(
                $extractResult['error_code'] ?? 'WEB_SEARCH_PARSE_FAILED',
                $extractResult['error'] ?? '解析搜索结果失败'
            );
        }

        $items = $extractResult['items'] ?? [];
        if (empty($items)) {
            return $this->failed('WEB_SEARCH_EMPTY', '没有找到可用搜索结果');
        }

        return $this->searchResult($query, $items, 'custom');
    }

    private function searchCustom(string $query, int $count, string $apiKey, int $timeout, string $endpoint): array {
        if ($endpoint === '') {
            return $this->failed('WEB_SEARCH_ENDPOINT_MISSING', '自定义搜索缺少 CHAT_WEB_SEARCH_ENDPOINT');
        }
        $payload = json_encode(['query' => $query, 'count' => $count], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response = $this->httpRequest('POST', $endpoint, ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey], $payload, $timeout, 1048576);
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        $json = json_decode((string)($response['body'] ?? ''), true);
        $rawItems = $json['items'] ?? $json['results'] ?? [];
        $items = [];
        foreach ((array)$rawItems as $item) {
            $items[] = $this->searchItem($item['title'] ?? '', $item['url'] ?? ($item['link'] ?? ''), $item['snippet'] ?? ($item['content'] ?? ''));
            if (count($items) >= $count) {
                break;
            }
        }
        return $this->searchResult($query, $items, 'custom');
    }

    private function searchResult(string $query, array $items, string $provider): array {
        $items = array_values(array_filter($items, function (array $item): bool {
            return $item['title'] !== '' || $item['url'] !== '' || $item['snippet'] !== '';
        }));
        if (empty($items)) {
            return $this->failed('WEB_SEARCH_EMPTY', '没有找到可用搜索结果');
        }
        $lines = [];
        foreach ($items as $index => $item) {
            $lines[] = '[' . ($index + 1) . '] ' . $item['title'] . "\n" . $item['url'] . "\n" . $item['snippet'];
        }
        return [
            'status' => 'completed',
            'type' => 'json',
            'content' => "搜索关键词：{$query}\n" . implode("\n\n", $lines),
            'data' => [
                'query' => $query,
                'provider' => $provider,
                'items' => $items,
            ],
            'metadata' => [],
        ];
    }

    private function searchItem($title, $url, $snippet): array {
        return [
            'title' => $this->limitText($this->cleanText((string)$title), 120),
            'url' => trim((string)$url),
            'snippet' => $this->limitText($this->cleanText((string)$snippet), 300),
        ];
    }

    private function httpRequest(string $method, string $url, array $headers = [], ?string $payload = null, int $timeout = 12, int $maxBytes = 1048576, array $safeTarget = []): array {
        $ch = curl_init($url);
        if ($ch === false) {
            return $this->failed('HTTP_INIT_FAILED', '网络请求初始化失败');
        }
        $body = '';
        $truncated = false;
        $headers[] = 'User-Agent: Sixiangxingkong-ChatTools/1.0';
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => AppConfig::bool('SSL_VERIFY', true),
            CURLOPT_SSL_VERIFYHOST => AppConfig::bool('SSL_VERIFY', true) ? 2 : 0,
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, &$truncated, $maxBytes): int {
                $remaining = $maxBytes - strlen($body);
                if ($remaining <= 0) {
                    $truncated = true;
                    return 0;
                }
                if (strlen($chunk) > $remaining) {
                    $body .= substr($chunk, 0, $remaining);
                    $truncated = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (!empty($safeTarget['resolve'])) {
            $options[CURLOPT_RESOLVE] = [$safeTarget['resolve']];
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $error = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($ok === false && !$truncated) {
            return $this->failed('HTTP_REQUEST_FAILED', $error !== '' ? $error : '网络请求失败', ['http_code' => $httpCode]);
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return $this->failed('HTTP_STATUS_ERROR', '网络请求返回 HTTP ' . $httpCode, ['http_code' => $httpCode, 'body' => $this->limitText($body, 300)]);
        }
        return [
            'status' => 'completed',
            'type' => 'raw',
            'body' => $body,
            'http_code' => $httpCode,
            'content_type' => $contentType,
            'truncated' => $truncated,
        ];
    }

    private function validatePublicHttpUrl(string $url): array {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $this->failed('URL_INVALID', '网址格式无效');
        }
        $scheme = strtolower((string)$parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return $this->failed('URL_SCHEME_BLOCKED', '只允许读取 http/https 网址');
        }
        $host = strtolower(trim((string)$parts['host'], '[]'));
        if ($host === 'localhost' || $host === '0.0.0.0' || $host === '::1' || substr($host, -6) === '.local') {
            return $this->failed('URL_HOST_BLOCKED', '不允许读取本机或内网地址');
        }
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $resolved = gethostbynamel($host);
            if ($resolved === false || empty($resolved)) {
                return $this->failed('URL_DNS_FAILED', '域名解析失败');
            }
            $ips = $resolved;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $this->failed('URL_IP_BLOCKED', '不允许读取内网、保留或本机地址');
            }
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        return [
            'status' => 'ok',
            'host' => $host,
            'port' => $port,
            'resolve' => filter_var($host, FILTER_VALIDATE_IP) ? '' : ($host . ':' . $port . ':' . $ips[0]),
        ];
    }

    private function cleanText(string $text): string {
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        return trim($text);
    }

    private function limitText(string $text, int $maxChars): string {
        if ($maxChars <= 0) {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $maxChars ? mb_substr($text, 0, $maxChars, 'UTF-8') . '…' : $text;
        }
        return strlen($text) > $maxChars ? substr($text, 0, $maxChars) . '…' : $text;
    }

    private function settingString(array $context, string $settingKey, string $envKey, string $default): string {
        $settings = is_array($context['settings'] ?? null) ? $context['settings'] : [];
        if (array_key_exists($settingKey, $settings)) {
            $value = trim((string)$settings[$settingKey]);
            if ($value !== '' && strpos($value, '****') === false) {
                return $value;
            }
        }
        return AppConfig::get($envKey, $default);
    }

    private function settingInt(array $context, string $settingKey, string $envKey, int $default): int {
        $settings = is_array($context['settings'] ?? null) ? $context['settings'] : [];
        if (array_key_exists($settingKey, $settings)) {
            return (int)$settings[$settingKey];
        }
        return AppConfig::int($envKey, $default);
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
}
