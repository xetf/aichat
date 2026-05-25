<?php

return new class() {
    public function up(PDO $pdo): void {
        $now = app_now();
        $settingStmt = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type, updated_at) VALUES (:key, :value, :type, :updated_at)");
        $settingStmt->execute([
            ':key' => 'chat.image_tool_analyze_provider_id',
            ':value' => '0',
            ':type' => 'integer',
            ':updated_at' => $now,
        ]);

        $schema = [
            'type' => 'object',
            'properties' => [
                'question' => ['type' => 'string', 'description' => 'The user question or analysis request for the image. Preserve intent and do not invent details.'],
                'source_image_id' => ['type' => 'integer', 'description' => 'Conversation image asset id. Omit only when the user clearly means the referenced, uploaded, or most recent image.'],
            ],
            'required' => ['question'],
            'additionalProperties' => false,
        ];
        $toolStmt = $pdo->prepare("INSERT INTO chat_tools
            (name, title, description, parameters_schema, executor_type, executor_config, result_type, is_async, timeout_seconds, enabled, status, requires_confirmation, max_context_chars, summary_policy, permission_level, cost_level, rate_limit_json, version, metadata, created_at, updated_at)
            VALUES (:name, :title, :description, :parameters_schema, 'local', :executor_config, 'text', 0, 120, 1, 'enabled', 0, 2000, 'auto', 'user', 'paid', '{}', 1, '{}', :created_at, :updated_at)
            ON CONFLICT(name) DO UPDATE SET
                title = excluded.title,
                description = excluded.description,
                parameters_schema = excluded.parameters_schema,
                result_type = excluded.result_type,
                timeout_seconds = excluded.timeout_seconds,
                max_context_chars = excluded.max_context_chars,
                cost_level = excluded.cost_level,
                updated_at = excluded.updated_at");
        $toolStmt->execute([
            ':name' => 'analyze_image',
            ':title' => 'Analyze image',
            ':description' => 'Analyze a referenced, uploaded, or recent conversation image using the configured vision model. Use this when the user asks what is in an image, asks for visual critique, comparison, OCR-like reading, or other image understanding. Do not use it for image editing; use edit_image for modifications.',
            ':parameters_schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'analyze_image'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
    }

    public function down(PDO $pdo): void {
    }
};
