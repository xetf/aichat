<?php

require_once __DIR__ . '/ChatProviderEndpointResolver.php';

class ChatImageGenerationService {
    private PDO $pdo;
    private ChatImageStorageService $storage;

    public function __construct(PDO $pdo, ?ChatImageStorageService $storage = null) {
        $this->pdo = $pdo;
        $this->storage = $storage ?: new ChatImageStorageService($pdo);
    }

    public function generate(array $provider, int $userId, int $conversationId, int $assistantMessageId, string $prompt, array $options = [], ?array $sourceAsset = null): array {
        $prompt = trim($prompt);
        if ($prompt === '') {
            return $this->failed('IMAGE_PROMPT_REQUIRED', 'Missing image prompt.');
        }
        $sourceImage = null;
        if ($sourceAsset !== null) {
            try {
                $sourceImage = $this->storage->modelAttachmentFromAsset($sourceAsset);
            } catch (Throwable $e) {
                return $this->failed('IMAGE_SOURCE_UNAVAILABLE', $e->getMessage());
            }
        }
        $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
        $route = $this->providerImageRoute($provider, 'generate');
        if (empty($caps['output']['image']) && !in_array($route, ['images_generations', 'responses', 'chat_completions'], true)) {
            return $this->failed('IMAGE_PROVIDER_UNSUPPORTED', 'Selected provider is not configured for image output.');
        }
        if ($route === 'images_edits') {
            return $this->failed('IMAGE_PROVIDER_UNSUPPORTED', 'Selected image provider endpoint is /images/edits, which requires a source image. Use an image generation endpoint for text-to-image.');
        }
        if ($route === 'images_generations' && $sourceImage !== null) {
            return $this->failed('IMAGE_REFERENCE_UNSUPPORTED', 'Selected image provider endpoint is /images/generations, which cannot use a reference image. Use /images/edits, /responses, or a chat image model with image input.');
        }
        if ($route === 'embeddings') {
            return $this->failed('IMAGE_PROVIDER_UNSUPPORTED', 'Selected image provider endpoint is /embeddings, which cannot generate images.');
        }
        if ($route === 'images_generations') {
            return $this->generateWithImagesEndpoint($provider, $userId, $conversationId, $assistantMessageId, $prompt, $options);
        }
        if ($route === 'responses') {
            return $this->generateWithResponsesEndpoint($provider, $userId, $conversationId, $assistantMessageId, $prompt, $options, $sourceImage);
        }
        return $this->generateWithChatCompletions($provider, $userId, $conversationId, $assistantMessageId, $prompt, $options, $sourceImage);
    }

    private function providerImageRoute(array $provider, string $operation): string {
        $route = ChatProviderEndpointResolver::routeType($provider);
        return in_array($route, ['images_generations', 'images_edits', 'responses', 'embeddings'], true)
            ? $route
            : 'chat_completions';
    }

    private function imageEndpointUrl(array $provider, string $endpoint): string {
        return ChatProviderEndpointResolver::resolveUrl($provider);
    }

    public function edit(array $provider, int $userId, int $conversationId, int $assistantMessageId, array $sourceAsset, string $instruction, array $options = []): array {
        $instruction = trim($instruction);
        if ($instruction === '') {
            return $this->failed('IMAGE_EDIT_INSTRUCTION_REQUIRED', 'Missing image edit instruction.');
        }
        try {
            $image = $this->storage->modelAttachmentFromAsset($sourceAsset);
        } catch (Throwable $e) {
            return $this->failed('IMAGE_SOURCE_UNAVAILABLE', $e->getMessage());
        }

        $sourceId = (int)($sourceAsset['id'] ?? 0);
        $prompt = "Edit the attached image according to the user's instruction. Return the edited image as the actual image result, not only a textual description.\n\nInstruction:\n" . $instruction;
        $options['source_asset_id'] = $sourceId;
        $options['asset_metadata'] = array_merge(is_array($options['asset_metadata'] ?? null) ? $options['asset_metadata'] : [], [
            'parent_asset_id' => $sourceId,
            'edit_instruction' => $this->limitText($instruction, 1000),
        ]);

        $route = $this->providerImageRoute($provider, 'edit');
        if ($route === 'images_edits') {
            return $this->editWithImagesEndpoint($provider, $userId, $conversationId, $assistantMessageId, $sourceAsset, $instruction, $options);
        }
        if ($route === 'images_generations') {
            return $this->failed('IMAGE_EDIT_UNSUPPORTED', 'Selected edit provider endpoint is /images/generations, which cannot edit an existing image. Use /images/edits, /responses, or a chat image model with image input.');
        }
        if ($route === 'embeddings') {
            return $this->failed('IMAGE_EDIT_UNSUPPORTED', 'Selected edit provider endpoint is /embeddings, which cannot edit images.');
        }
        if ($route === 'responses') {
            return $this->editWithResponsesEndpoint($provider, $userId, $conversationId, $assistantMessageId, $instruction, $options, $image);
        }
        return $this->generateWithChatCompletions($provider, $userId, $conversationId, $assistantMessageId, $prompt, $options, $image);
    }

    private function generateWithImagesEndpoint(array $provider, int $userId, int $conversationId, int $assistantMessageId, string $prompt, array $options): array {
        foreach (['api_key', 'model'] as $required) {
            if (trim((string)($provider[$required] ?? '')) === '') {
                return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Image provider is missing ' . $required . '.');
            }
        }
        if (trim($this->imageEndpointUrl($provider, 'generations')) === '') {
            return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Image provider is missing endpoint URL.');
        }
        $payload = [
            'model' => (string)$provider['model'],
            'prompt' => $prompt,
            'n' => $this->normalizeCount($options['n'] ?? 1, (int)($options['max_count'] ?? 4)),
            'size' => $this->normalizeSize((string)($options['size'] ?? '1024x1024')),
        ];
        $quality = $this->normalizeQuality((string)($options['quality'] ?? 'standard'));
        if ($quality !== 'standard') {
            $payload['quality'] = $quality;
        }
        foreach (($provider['extra_params'] ?? []) as $key => $value) {
            if (!array_key_exists($key, $payload)) {
                $payload[$key] = $value;
            }
        }

        $response = $this->postJson($this->imageEndpointUrl($provider, 'generations'), $payload, (string)$provider['api_key'], is_array($provider['extra_headers'] ?? null) ? $provider['extra_headers'] : [], (int)($options['timeout_seconds'] ?? 120));
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        $data = json_decode((string)($response['body'] ?? ''), true);
        if (!is_array($data)) {
            return $this->failed('IMAGE_RESPONSE_PARSE_FAILED', 'Image response is not valid JSON.');
        }
        if (isset($data['error'])) {
            $providerMessage = $data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $this->failed('IMAGE_PROVIDER_ERROR', (string)$providerMessage);
        }
        $items = is_array($data['data'] ?? null) ? $data['data'] : [];
        if (empty($items)) {
            return $this->failed('IMAGE_RESPONSE_EMPTY', 'Image response did not contain image data.');
        }

        $attachments = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $attachment = [
                'kind' => 'image',
                'name' => 'generated-' . ($index + 1) . '.png',
                'mime' => 'image/png',
                'size' => 0,
                'revised_prompt' => (string)($item['revised_prompt'] ?? ''),
                'metadata' => $this->assetMetadata($options, 'images_generations'),
            ];
            if (!empty($item['b64_json'])) {
                $attachment['data_url'] = 'data:image/png;base64,' . (string)$item['b64_json'];
            } elseif (!empty($item['url'])) {
                $attachment['url'] = (string)$item['url'];
            } else {
                continue;
            }
            $attachments[] = $attachment;
        }

        return $this->finalizeAttachments($attachments, $provider, $userId, $conversationId, $assistantMessageId, (string)($options['source'] ?? 'agent_image_generation'), [
            'image_api' => 'images_generations',
            'prompt' => $this->limitText($prompt, 1000),
            'size' => (string)$payload['size'],
            'quality' => $quality,
        ]);
    }

    private function editWithImagesEndpoint(array $provider, int $userId, int $conversationId, int $assistantMessageId, array $sourceAsset, string $instruction, array $options): array {
        foreach (['api_key', 'model'] as $required) {
            if (trim((string)($provider[$required] ?? '')) === '') {
                return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Image edit provider is missing ' . $required . '.');
            }
        }
        if (trim($this->imageEndpointUrl($provider, 'edits')) === '') {
            return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Image edit provider is missing endpoint URL.');
        }
        try {
            $path = $this->storage->absolutePath($sourceAsset);
        } catch (Throwable $e) {
            return $this->failed('IMAGE_SOURCE_UNAVAILABLE', $e->getMessage());
        }
        if (!is_file($path) || !is_readable($path)) {
            return $this->failed('IMAGE_SOURCE_UNAVAILABLE', 'Source image file is not readable.');
        }
        if (!class_exists('CURLFile')) {
            return $this->failed('CURL_FILE_NOT_AVAILABLE', 'PHP CURLFile is not available.');
        }
        $mime = (string)($sourceAsset['mime'] ?? 'image/png');
        if (strpos($mime, 'image/') !== 0) {
            $mime = 'image/png';
        }
        $payload = [
            'model' => (string)$provider['model'],
            'prompt' => $instruction,
            'image' => new CURLFile($path, $mime, basename($path)),
            'n' => $this->normalizeCount($options['n'] ?? 1, (int)($options['max_count'] ?? 4)),
            'size' => $this->normalizeSize((string)($options['size'] ?? '1024x1024')),
        ];
        $quality = $this->normalizeQuality((string)($options['quality'] ?? 'standard'));
        if ($quality !== 'standard') {
            $payload['quality'] = $quality;
        }
        foreach (($provider['extra_params'] ?? []) as $key => $value) {
            if (!array_key_exists($key, $payload) && !is_array($value) && !is_object($value)) {
                $payload[$key] = $value;
            }
        }

        $response = $this->postMultipart($this->imageEndpointUrl($provider, 'edits'), $payload, (string)$provider['api_key'], is_array($provider['extra_headers'] ?? null) ? $provider['extra_headers'] : [], (int)($options['timeout_seconds'] ?? 120));
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        $data = json_decode((string)($response['body'] ?? ''), true);
        if (!is_array($data)) {
            return $this->failed('IMAGE_RESPONSE_PARSE_FAILED', 'Image edit response is not valid JSON.');
        }
        if (isset($data['error'])) {
            $providerMessage = $data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $this->failed('IMAGE_PROVIDER_ERROR', (string)$providerMessage);
        }

        $attachments = $this->attachmentsFromOpenAiImageItems(is_array($data['data'] ?? null) ? $data['data'] : [], $options, 'images_edits');
        return $this->finalizeAttachments($attachments, $provider, $userId, $conversationId, $assistantMessageId, (string)($options['source'] ?? 'agent_image_edit'), [
            'image_api' => 'images_edits',
            'prompt' => $this->limitText($instruction, 1000),
            'source_asset_id' => (int)($options['source_asset_id'] ?? 0),
            'size' => (string)$payload['size'],
            'quality' => $quality,
        ]);
    }

    private function generateWithResponsesEndpoint(array $provider, int $userId, int $conversationId, int $assistantMessageId, string $prompt, array $options, ?array $sourceImage = null): array {
        foreach (['api_key', 'model'] as $required) {
            if (trim((string)($provider[$required] ?? '')) === '') {
                return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Responses image provider is missing ' . $required . '.');
            }
        }
        if (trim($this->imageEndpointUrl($provider, 'responses')) === '') {
            return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Responses image provider is missing endpoint URL.');
        }
        $responseOptions = $options;
        $responseOptions['image_action'] = 'generate';
        $inputContent = [
            ['type' => 'input_text', 'text' => $prompt],
        ];
        if ($sourceImage !== null && !empty($sourceImage['data_url'])) {
            $inputContent[] = ['type' => 'input_image', 'image_url' => (string)$sourceImage['data_url']];
        }
        $payload = $this->responsesImagePayload($provider, [
            [
                'role' => 'user',
                'content' => $inputContent,
            ],
        ], $responseOptions);
        $response = $this->postJson($this->imageEndpointUrl($provider, 'responses'), $payload, (string)$provider['api_key'], is_array($provider['extra_headers'] ?? null) ? $provider['extra_headers'] : [], (int)($options['timeout_seconds'] ?? 120));
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        return $this->finalizeResponsesImages($response, $provider, $userId, $conversationId, $assistantMessageId, (string)($options['source'] ?? 'agent_image_generation'), [
            'image_api' => 'responses',
            'prompt' => $this->limitText($prompt, 1000),
        ], $options);
    }

    private function editWithResponsesEndpoint(array $provider, int $userId, int $conversationId, int $assistantMessageId, string $instruction, array $options, array $sourceImage): array {
        foreach (['api_key', 'model'] as $required) {
            if (trim((string)($provider[$required] ?? '')) === '') {
                return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Responses image edit provider is missing ' . $required . '.');
            }
        }
        if (trim($this->imageEndpointUrl($provider, 'responses')) === '') {
            return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Responses image edit provider is missing endpoint URL.');
        }
        if (empty($sourceImage['data_url'])) {
            return $this->failed('IMAGE_SOURCE_UNAVAILABLE', 'Source image data is unavailable.');
        }
        $responseOptions = $options;
        $responseOptions['image_action'] = 'edit';
        $payload = $this->responsesImagePayload($provider, [
            [
                'role' => 'user',
                'content' => [
                    ['type' => 'input_text', 'text' => 'Edit the attached image according to this instruction and return the edited image: ' . $instruction],
                    ['type' => 'input_image', 'image_url' => (string)$sourceImage['data_url']],
                ],
            ],
        ], $responseOptions);
        $response = $this->postJson($this->imageEndpointUrl($provider, 'responses'), $payload, (string)$provider['api_key'], is_array($provider['extra_headers'] ?? null) ? $provider['extra_headers'] : [], (int)($options['timeout_seconds'] ?? 120));
        if (($response['status'] ?? '') !== 'completed') {
            return $response;
        }
        return $this->finalizeResponsesImages($response, $provider, $userId, $conversationId, $assistantMessageId, (string)($options['source'] ?? 'agent_image_edit'), [
            'image_api' => 'responses',
            'prompt' => $this->limitText($instruction, 1000),
            'source_asset_id' => (int)($options['source_asset_id'] ?? 0),
        ], $options);
    }

    private function generateWithChatCompletions(array $provider, int $userId, int $conversationId, int $assistantMessageId, string $prompt, array $options, ?array $sourceImage = null): array {
        foreach (['api_key', 'model'] as $required) {
            if (trim((string)($provider[$required] ?? '')) === '') {
                return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Image provider is missing ' . $required . '.');
            }
        }
        if (trim(ChatProviderEndpointResolver::resolveUrl($provider)) === '') {
            return $this->failed('IMAGE_PROVIDER_INCOMPLETE', 'Image provider is missing endpoint URL.');
        }
        $content = [
            ['type' => 'text', 'text' => $prompt],
        ];
        if ($sourceImage !== null && !empty($sourceImage['data_url'])) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => (string)$sourceImage['data_url']]];
        }
        $messages = [
            [
                'role' => 'system',
                'content' => 'You are an image generation tool. When the request asks for an image, produce the actual image result. Do not answer with only a text description.',
            ],
            [
                'role' => 'user',
                'content' => $content,
            ],
        ];
        $requestOptions = [
            'disable_reasoning' => true,
            'timeout_seconds' => max(30, (int)($options['timeout_seconds'] ?? 120)),
            'call_purpose' => 'agent_image_tool',
        ];
        $size = $this->normalizeSize((string)($options['size'] ?? ''));
        if ($size !== '') {
            $requestOptions['size'] = $size;
        }
        $quality = $this->normalizeQuality((string)($options['quality'] ?? ''));
        if ($quality !== '') {
            $requestOptions['quality'] = $quality;
        }
        $n = $this->normalizeCount($options['n'] ?? 1, (int)($options['max_count'] ?? 4));
        if ($n > 1) {
            $requestOptions['n'] = $n;
        }

        $client = new ChatAIClient($provider);
        $result = $client->completeMessages($messages, $requestOptions);
        if (($result['status'] ?? '') !== 'success') {
            return $this->failed('IMAGE_CHAT_COMPLETION_FAILED', (string)($result['message'] ?? 'Image model request failed.'));
        }
        $text = (string)($result['data'] ?? '');
        try {
            $localized = $this->storage->localizeMarkdownImages(
                $text,
                $userId,
                $conversationId,
                $assistantMessageId,
                'assistant',
                (string)($options['source'] ?? 'agent_image_generation'),
                $this->assetMetadata($options, 'chat_completions')
            );
        } catch (Throwable $e) {
            return $this->failed('IMAGE_LOCALIZE_FAILED', $e->getMessage());
        }
        $attachments = is_array($localized['attachments'] ?? null) ? array_values(array_filter($localized['attachments'], static function ($attachment): bool {
            return is_array($attachment) && strtolower((string)($attachment['mime'] ?? '')) !== 'image/svg+xml';
        })) : [];
        if (empty($attachments)) {
            return $this->failed('IMAGE_CHAT_COMPLETION_NO_IMAGE', 'Image model did not return a localizable image. Raw response: ' . $this->limitText($text, 500));
        }
        return $this->finalizeAttachments($attachments, $provider, $userId, $conversationId, $assistantMessageId, (string)($options['source'] ?? 'agent_image_generation'), [
            'image_api' => 'chat_completions',
            'prompt' => $this->limitText($prompt, 1000),
            'raw_text' => $this->limitText((string)($localized['content'] ?? $text), 1000),
            'source_asset_id' => (int)($options['source_asset_id'] ?? 0),
        ]);
    }

    private function extractSvgImage(string $text): string {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (preg_match('/```(?:svg|xml)?\s*(<svg\b[\s\S]*?<\/svg>)\s*```/i', $text, $match)) {
            return $this->sanitizeSvg((string)$match[1]);
        }
        if (preg_match('/<svg\b[\s\S]*?<\/svg>/i', $text, $match)) {
            return $this->sanitizeSvg((string)$match[0]);
        }
        return '';
    }

    private function sanitizeSvg(string $svg): string {
        $svg = trim($svg);
        if ($svg === '') {
            return '';
        }
        $svg = preg_replace('/<\?xml[\s\S]*?\?>/i', '', $svg) ?? $svg;
        $svg = preg_replace('/<!DOCTYPE[\s\S]*?>/i', '', $svg) ?? $svg;
        $svg = preg_replace('/<script\b[\s\S]*?<\/script>/i', '', $svg) ?? $svg;
        $svg = preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $svg) ?? $svg;
        $svg = preg_replace('/javascript\s*:/i', '', $svg) ?? $svg;
        $svg = trim($svg);
        if (!preg_match('/^<svg\b/i', $svg) || stripos($svg, '</svg>') === false) {
            return '';
        }
        return $svg;
    }

    private function finalizeAttachments(array $attachments, array $provider, int $userId, int $conversationId, int $assistantMessageId, string $source, array $metadata): array {
        if (empty($attachments)) {
            return $this->failed('IMAGE_RESPONSE_NO_IMAGE', 'Image response did not contain usable image data.');
        }
        try {
            $localized = $this->storage->localizeAttachments($attachments, $userId, $conversationId, $assistantMessageId, 'assistant', $source);
        } catch (Throwable $e) {
            return $this->failed('IMAGE_SAVE_FAILED', $e->getMessage());
        }
        $assetIds = [];
        $saveErrors = [];
        foreach ($localized as $attachment) {
            if (is_array($attachment) && (int)($attachment['asset_id'] ?? 0) > 0) {
                $assetIds[] = (int)$attachment['asset_id'];
            } elseif (is_array($attachment) && trim((string)($attachment['_localize_error'] ?? '')) !== '') {
                $saveErrors[] = trim((string)$attachment['_localize_error']);
            }
        }
        if (empty($assetIds)) {
            $detail = !empty($saveErrors)
                ? implode('; ', array_slice(array_values(array_unique($saveErrors)), 0, 3))
                : 'Generated images could not be saved as local assets.';
            return $this->failed('IMAGE_SAVE_FAILED', $detail);
        }
        $count = count($assetIds);
        return [
            'status' => 'completed',
            'type' => 'image',
            'content' => 'Generated ' . $count . ' image' . ($count === 1 ? '' : 's') . '. image_id=' . implode(',', $assetIds),
            'data' => [
                'attachments' => $localized,
                'images' => $localized,
                'asset_ids' => $assetIds,
                'provider' => [
                    'provider_type' => (string)($provider['provider_type'] ?? ''),
                    'model' => (string)($provider['model'] ?? ''),
                ],
            ],
            'metadata' => $metadata,
        ];
    }

    private function attachmentsFromOpenAiImageItems(array $items, array $options, string $imageApi): array {
        $attachments = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $attachment = [
                'kind' => 'image',
                'name' => 'generated-' . ($index + 1) . '.png',
                'mime' => 'image/png',
                'size' => 0,
                'revised_prompt' => (string)($item['revised_prompt'] ?? ''),
                'metadata' => $this->assetMetadata($options, $imageApi),
            ];
            if (!empty($item['b64_json'])) {
                $attachment['data_url'] = 'data:image/png;base64,' . (string)$item['b64_json'];
            } elseif (!empty($item['url'])) {
                $attachment['url'] = (string)$item['url'];
            } else {
                continue;
            }
            $attachments[] = $attachment;
        }
        return $attachments;
    }

    private function responsesImagePayload(array $provider, array $input, array $options): array {
        $payload = [
            'model' => (string)$provider['model'],
            'input' => $input,
            'tools' => [
                ['type' => 'image_generation'],
            ],
        ];
        $size = $this->normalizeSize((string)($options['size'] ?? ''));
        $quality = $this->normalizeQuality((string)($options['quality'] ?? ''));
        if ($size !== '') {
            $payload['tools'][0]['size'] = $size;
        }
        if ($quality !== '') {
            $payload['tools'][0]['quality'] = $quality;
        }
        $action = trim((string)($options['image_action'] ?? ''));
        if (in_array($action, ['generate', 'edit', 'auto'], true)) {
            $payload['tools'][0]['action'] = $action;
        }
        foreach (($provider['extra_params'] ?? []) as $key => $value) {
            if (!array_key_exists($key, $payload)) {
                $payload[$key] = $value;
            }
        }
        return $payload;
    }

    private function finalizeResponsesImages(array $response, array $provider, int $userId, int $conversationId, int $assistantMessageId, string $source, array $metadata, array $options): array {
        $data = json_decode((string)($response['body'] ?? ''), true);
        if (!is_array($data)) {
            return $this->failed('IMAGE_RESPONSE_PARSE_FAILED', 'Responses image result is not valid JSON.');
        }
        if (isset($data['error'])) {
            $providerMessage = $data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $this->failed('IMAGE_PROVIDER_ERROR', (string)$providerMessage);
        }
        $attachments = $this->attachmentsFromResponsesPayload($data, $options);
        return $this->finalizeAttachments($attachments, $provider, $userId, $conversationId, $assistantMessageId, $source, $metadata);
    }

    private function attachmentsFromResponsesPayload(array $payload, array $options): array {
        $attachments = [];
        $this->collectResponseImages($payload, $attachments, $options);
        return $attachments;
    }

    private function collectResponseImages($value, array &$attachments, array $options): void {
        if (!is_array($value)) {
            return;
        }
        $type = (string)($value['type'] ?? '');
        $b64 = '';
        if ($type === 'image_generation_call' && !empty($value['result'])) {
            $b64 = (string)$value['result'];
        } elseif (!empty($value['b64_json'])) {
            $b64 = (string)$value['b64_json'];
        } elseif (!empty($value['image_base64'])) {
            $b64 = (string)$value['image_base64'];
        }
        if ($b64 !== '') {
            $attachments[] = [
                'kind' => 'image',
                'name' => 'generated-' . (count($attachments) + 1) . '.png',
                'mime' => 'image/png',
                'size' => 0,
                'data_url' => 'data:image/png;base64,' . $b64,
                'metadata' => $this->assetMetadata($options, 'responses'),
            ];
        } elseif (!empty($value['url']) && is_string($value['url']) && preg_match('#^https?://#i', $value['url'])) {
            $attachments[] = [
                'kind' => 'image',
                'name' => 'generated-' . (count($attachments) + 1) . '.png',
                'mime' => 'image/png',
                'size' => 0,
                'url' => (string)$value['url'],
                'metadata' => $this->assetMetadata($options, 'responses'),
            ];
        }
        foreach ($value as $child) {
            if (is_array($child)) {
                $this->collectResponseImages($child, $attachments, $options);
            }
        }
    }

    private function postJson(string $url, array $payload, string $apiKey, array $extraHeaders, int $timeout): array {
        if (!function_exists('curl_init')) {
            return $this->failed('CURL_NOT_AVAILABLE', 'PHP curl extension is not available.');
        }
        $headers = [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        foreach ($extraHeaders as $key => $value) {
            if ((string)$value !== '') {
                $headers[] = $key . ': ' . $value;
            }
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return $this->failed('CURL_INIT_FAILED', 'Failed to initialize curl.');
        }
        $sslVerify = AppConfig::bool('SSL_VERIFY', true);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_TIMEOUT => max(30, min(1800, $timeout)),
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $sslVerify,
            CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
        ]);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($error || $body === false) {
            return $this->failed('IMAGE_HTTP_FAILED', $error ?: 'Image HTTP request failed.');
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return $this->failed('IMAGE_HTTP_' . $httpCode, 'Image API returned HTTP ' . $httpCode . ': ' . substr((string)$body, 0, 500));
        }
        return [
            'status' => 'completed',
            'body' => (string)$body,
            'http_code' => $httpCode,
        ];
    }

    private function postMultipart(string $url, array $payload, string $apiKey, array $extraHeaders, int $timeout): array {
        if (!function_exists('curl_init')) {
            return $this->failed('CURL_NOT_AVAILABLE', 'PHP curl extension is not available.');
        }
        $headers = [
            'Authorization: Bearer ' . $apiKey,
            'Accept: application/json',
        ];
        foreach ($extraHeaders as $key => $value) {
            if ((string)$value !== '') {
                $headers[] = $key . ': ' . $value;
            }
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return $this->failed('CURL_INIT_FAILED', 'Failed to initialize curl.');
        }
        $sslVerify = AppConfig::bool('SSL_VERIFY', true);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => max(30, min(1800, $timeout)),
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $sslVerify,
            CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
        ]);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($error || $body === false) {
            return $this->failed('IMAGE_HTTP_FAILED', $error ?: 'Image HTTP request failed.');
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return $this->failed('IMAGE_HTTP_' . $httpCode, 'Image API returned HTTP ' . $httpCode . ': ' . substr((string)$body, 0, 500));
        }
        return [
            'status' => 'completed',
            'body' => (string)$body,
            'http_code' => $httpCode,
        ];
    }

    private function assetMetadata(array $options, string $imageApi): array {
        return array_merge(is_array($options['asset_metadata'] ?? null) ? $options['asset_metadata'] : [], [
            'image_api' => $imageApi,
            'tool_name' => (string)($options['tool_name'] ?? ''),
            'agent_run_id' => (string)($options['agent_run_id'] ?? ''),
            'tool_run_id' => (int)($options['tool_run_id'] ?? 0),
        ]);
    }

    private function normalizeSize(string $size): string {
        $size = trim($size);
        return $size !== '' && preg_match('/^\d{3,5}x\d{3,5}$/', $size) ? $size : ($size === '' ? '' : '1024x1024');
    }

    private function normalizeQuality(string $quality): string {
        $quality = trim($quality);
        if ($quality === '') {
            return '';
        }
        return in_array($quality, ['standard', 'hd', 'high', 'medium', 'low', 'auto'], true) ? $quality : 'standard';
    }

    private function normalizeCount($count, int $maxCount): int {
        $maxCount = max(1, min(8, $maxCount));
        return max(1, min($maxCount, (int)$count));
    }

    private function limitText(string $text, int $maxChars): string {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $maxChars ? mb_substr($text, 0, $maxChars, 'UTF-8') . '...' : $text;
        }
        return strlen($text) > $maxChars ? substr($text, 0, $maxChars) . '...' : $text;
    }

    private function failed(string $code, string $message): array {
        return [
            'status' => 'failed',
            'type' => 'image',
            'error_code' => $code,
            'error' => $message,
            'metadata' => [],
        ];
    }
}
