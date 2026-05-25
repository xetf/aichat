<?php

return new class() {
    public function up(PDO $pdo): void {
        $now = app_now();
        $settings = [
            ['chat.image_tool_enabled', 'false', 'boolean'],
            ['chat.image_tool_generate_provider_id', '0', 'integer'],
            ['chat.image_tool_edit_provider_id', '0', 'integer'],
            ['chat.image_tool_default_size', '1024x1024', 'string'],
            ['chat.image_tool_default_quality', 'standard', 'string'],
            ['chat.image_tool_max_count', '1', 'integer'],
            ['chat.image_tool_timeout_seconds', '120', 'integer'],
        ];
        $settingStmt = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type, updated_at) VALUES (:key, :value, :type, :updated_at)");
        foreach ($settings as $setting) {
            $settingStmt->execute([
                ':key' => $setting[0],
                ':value' => $setting[1],
                ':type' => $setting[2],
                ':updated_at' => $now,
            ]);
        }

        $toolStmt = $pdo->prepare("INSERT OR IGNORE INTO chat_tools
            (name, title, description, parameters_schema, executor_type, executor_config, result_type, is_async, timeout_seconds, enabled, status, requires_confirmation, max_context_chars, summary_policy, permission_level, cost_level, rate_limit_json, version, metadata, created_at, updated_at)
            VALUES (:name, :title, :description, :parameters_schema, 'local', :executor_config, 'image', 0, 120, 1, 'enabled', 0, 1200, 'auto', 'user', 'paid', '{}', 1, '{}', :created_at, :updated_at)");

        foreach ($this->tools() as $tool) {
            $toolStmt->execute([
                ':name' => $tool['name'],
                ':title' => $tool['title'],
                ':description' => $tool['description'],
                ':parameters_schema' => json_encode($tool['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':executor_config' => json_encode(['handler' => $tool['name']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }
    }

    public function down(PDO $pdo): void {
    }

    private function tools(): array {
        return [
            [
                'name' => 'generate_image',
                'title' => 'Generate image',
                'description' => 'Generate images using the configured image model. Preserve the user intent. You may lightly clarify the prompt, but do not add style, scene, lighting, size, quality, or image count unless the user explicitly asked for it.',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'prompt' => ['type' => 'string', 'description' => 'Image prompt to send to the image model. Keep clear user prompts unchanged; only lightly clarify ambiguous wording without changing intent.'],
                        'size' => ['type' => 'string', 'description' => 'Only include when the user explicitly requested size, aspect ratio, orientation, or resolution.'],
                        'quality' => ['type' => 'string', 'description' => 'Only include when the user explicitly requested quality.'],
                        'n' => ['type' => 'integer', 'description' => 'Only include when the user explicitly requested a number of images.'],
                    ],
                    'required' => ['prompt'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'edit_image',
                'title' => 'Edit image',
                'description' => 'Edit a recent, referenced, or uploaded conversation image using the configured image editing model. The source image is passed directly to the image model; do not invent details you have not seen. Preserve the user intent and describe only the requested change.',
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
    }
};
