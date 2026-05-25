<?php

return new class() {
    public function up(PDO $pdo): void {
        $now = app_now();
        $tools = [
            'analyze_image' => [
                'title' => 'Analyze image',
                'description' => 'Analyze a referenced, uploaded, or recent conversation image using the configured vision model. Use this only when the user asks what is in an image, asks for visual critique, comparison, OCR-like reading, or other image understanding. Do not use it as a preparatory step for image editing or image-to-image generation; when the user expects a new or modified image, call edit_image or generate_image with source_image_id so the image bytes go directly to the image model.',
                'result_type' => 'text',
                'timeout_seconds' => 120,
                'max_context_chars' => 2000,
                'cost_level' => 'paid',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'question' => ['type' => 'string', 'description' => 'The user question or analysis request for the image. Preserve intent and do not invent details.'],
                        'source_image_id' => ['type' => 'integer', 'description' => 'Conversation image asset id. Omit only when the user clearly means the referenced, uploaded, or most recent image.'],
                    ],
                    'required' => ['question'],
                    'additionalProperties' => false,
                ],
            ],
            'generate_image' => [
                'title' => 'Generate image',
                'description' => 'Generate images using the configured image model. Preserve the user intent. You may lightly clarify the prompt, but do not add style, scene, lighting, size, quality, or image count unless the user explicitly asked for it. If the user wants a new image based on an uploaded/referenced image, pass source_image_id when available so the source image is sent directly to the image model; do not call analyze_image first.',
                'result_type' => 'image',
                'timeout_seconds' => 120,
                'max_context_chars' => 1200,
                'cost_level' => 'paid',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'prompt' => ['type' => 'string', 'description' => 'Image prompt to send to the image model. Keep clear user prompts unchanged; only lightly clarify ambiguous wording without changing intent.'],
                        'source_image_id' => ['type' => 'integer', 'description' => 'Conversation image asset id to use as reference for image-to-image generation. Include when the user refers to a specific uploaded/referenced/recent image.'],
                        'size' => ['type' => 'string', 'description' => 'Only include when the user explicitly requested size, aspect ratio, orientation, or resolution.'],
                        'quality' => ['type' => 'string', 'description' => 'Only include when the user explicitly requested quality.'],
                        'n' => ['type' => 'integer', 'description' => 'Only include when the user explicitly requested a number of images.'],
                    ],
                    'required' => ['prompt'],
                    'additionalProperties' => false,
                ],
            ],
            'edit_image' => [
                'title' => 'Edit image',
                'description' => 'Edit a recent, referenced, or uploaded conversation image using the configured image editing model. The source image is passed directly to the image model; do not invent details you have not seen. Preserve the user intent and describe only the requested change. Do not call analyze_image first unless the user explicitly asks to understand the image before editing.',
                'result_type' => 'image',
                'timeout_seconds' => 120,
                'max_context_chars' => 1200,
                'cost_level' => 'paid',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'instruction' => ['type' => 'string', 'description' => 'Edit instruction for the image model. Preserve the user request; only clarify wording, and do not add unrelated visual changes.'],
                        'source_image_id' => ['type' => 'integer', 'description' => 'Conversation image asset id. Omit only when the user clearly means the most recent image.'],
                        'size' => ['type' => 'string', 'description' => 'Only include when the user explicitly requested size, aspect ratio, orientation, or resolution.'],
                        'quality' => ['type' => 'string', 'description' => 'Only include when the user explicitly requested quality.'],
                        'n' => ['type' => 'integer', 'description' => 'Only include when the user explicitly requested a number of edited images.'],
                    ],
                    'required' => ['instruction'],
                    'additionalProperties' => false,
                ],
            ],
        ];

        $stmt = $pdo->prepare("INSERT INTO chat_tools
            (name, title, description, parameters_schema, executor_type, executor_config, result_type, is_async, timeout_seconds, enabled, status, requires_confirmation, max_context_chars, summary_policy, permission_level, cost_level, rate_limit_json, version, metadata, created_at, updated_at)
            VALUES (:name, :title, :description, :parameters_schema, 'local', :executor_config, :result_type, 0, :timeout_seconds, 1, 'enabled', 0, :max_context_chars, 'auto', 'user', :cost_level, '{}', 2, '{}', :created_at, :updated_at)
            ON CONFLICT(name) DO UPDATE SET
                title = excluded.title,
                description = excluded.description,
                parameters_schema = excluded.parameters_schema,
                result_type = excluded.result_type,
                timeout_seconds = excluded.timeout_seconds,
                max_context_chars = excluded.max_context_chars,
                cost_level = excluded.cost_level,
                version = CASE WHEN chat_tools.version < 2 THEN 2 ELSE chat_tools.version END,
                updated_at = excluded.updated_at");
        foreach ($tools as $name => $tool) {
            $stmt->execute([
                ':name' => $name,
                ':title' => $tool['title'],
                ':description' => $tool['description'],
                ':parameters_schema' => json_encode($tool['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':executor_config' => json_encode(['handler' => $name], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':result_type' => $tool['result_type'],
                ':timeout_seconds' => (int)$tool['timeout_seconds'],
                ':max_context_chars' => (int)$tool['max_context_chars'],
                ':cost_level' => $tool['cost_level'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }
    }

    public function down(PDO $pdo): void {
    }
};
