<?php

return new class {
    public function up(PDO $pdo): void {
        $now = function_exists('app_now') ? app_now() : date('Y-m-d H:i:s');
        $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type, updated_at)
            VALUES (:key, :value, :type, :updated_at)");
        foreach ([
            ['chat.memory_v2_enabled', 'false', 'boolean'],
            ['chat.memory_v2_read_enabled', 'false', 'boolean'],
            ['chat.memory_v2_write_enabled', 'false', 'boolean'],
        ] as $setting) {
            $insert->execute([
                ':key' => $setting[0],
                ':value' => $setting[1],
                ':type' => $setting[2],
                ':updated_at' => $now,
            ]);
        }

        $tool = [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['create', 'update', 'merge', 'rewrite', 'archive', 'skip']],
                'content' => ['type' => 'string'],
                'kind' => ['type' => 'string', 'enum' => ['preference', 'fact', 'project', 'instruction', 'other']],
                'reason' => ['type' => 'string'],
                'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                'target_memory_id' => ['type' => 'integer', 'minimum' => 0],
                'related_memory_ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer', 'minimum' => 1],
                ],
            ],
            'required' => ['action', 'content', 'reason'],
            'additionalProperties' => false,
        ];
        $stmt = $pdo->prepare("INSERT OR IGNORE INTO chat_tools
            (name, title, description, parameters_schema, executor_type, executor_config, result_type, is_async, timeout_seconds, enabled, status, requires_confirmation, max_context_chars, summary_policy, permission_level, cost_level, rate_limit_json, version, metadata, created_at, updated_at)
            VALUES ('propose_memory_change', 'Propose memory change', :description, :parameters_schema, 'local', :executor_config, 'json', 0, 10, 1, 'enabled', 0, 1200, 'auto', 'user', 'free', '{}', 1, '{}', :created_at, :updated_at)");
        $stmt->execute([
            ':description' => 'Propose a reviewable long-term memory change. Use only for durable facts, preferences, project context, or explicit remember requests. Existing memories may include memory_id; use target_memory_id with update/rewrite/skip when a similar memory already exists instead of blindly creating a duplicate. Do not use for temporary state.',
            ':parameters_schema' => json_encode($tool, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'propose_memory_change'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DELETE FROM chat_settings WHERE setting_key IN ('chat.memory_v2_enabled', 'chat.memory_v2_read_enabled', 'chat.memory_v2_write_enabled')");
        $pdo->exec("UPDATE chat_tools SET enabled = 0, status = 'disabled', updated_at = CURRENT_TIMESTAMP WHERE name = 'propose_memory_change'");
    }
};
