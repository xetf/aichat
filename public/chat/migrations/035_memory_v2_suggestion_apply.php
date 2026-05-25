<?php

return new class {
    public function up(PDO $pdo): void {
        $schema = [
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
        $stmt = $pdo->prepare("UPDATE chat_tools
            SET description = :description,
                parameters_schema = :parameters_schema,
                updated_at = :updated_at
            WHERE name = 'propose_memory_change'");
        $stmt->execute([
            ':description' => 'Propose a long-term memory change when the user explicitly asks you to remember something, states a durable preference, gives stable project background, or corrects an existing long-term fact. Existing memories may include memory_id; use target_memory_id with update/rewrite/skip when a similar memory already exists instead of blindly creating a duplicate. High-confidence safe suggestions may be applied automatically by the system. Do not use it for temporary state, one-off tasks, current mood, location, schedule, or facts that are only relevant to this conversation.',
            ':parameters_schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':updated_at' => function_exists('app_now') ? app_now() : date('Y-m-d H:i:s'),
        ]);
    }

    public function down(PDO $pdo): void {
        $schema = [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['create', 'update', 'merge', 'rewrite', 'archive', 'skip']],
                'content' => ['type' => 'string'],
                'reason' => ['type' => 'string'],
                'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                'target_memory_id' => ['type' => 'integer', 'minimum' => 0],
            ],
            'required' => ['action', 'content', 'reason'],
            'additionalProperties' => false,
        ];
        $stmt = $pdo->prepare("UPDATE chat_tools
            SET description = :description,
                parameters_schema = :parameters_schema,
                updated_at = :updated_at
            WHERE name = 'propose_memory_change'");
        $stmt->execute([
            ':description' => 'Propose a reviewable long-term memory change. Use only for durable facts, preferences, project context, or explicit remember requests; do not use for temporary state.',
            ':parameters_schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':updated_at' => function_exists('app_now') ? app_now() : date('Y-m-d H:i:s'),
        ]);
    }
};
