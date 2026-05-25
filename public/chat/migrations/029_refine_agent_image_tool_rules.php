<?php

return new class() {
    public function up(PDO $pdo): void {
        $now = app_now();
        $stmt = $pdo->prepare("UPDATE chat_tools
            SET description = :description,
                parameters_schema = :parameters_schema,
                updated_at = :updated_at
            WHERE name = :name AND deleted_at IS NULL");
        foreach ($this->tools() as $tool) {
            $stmt->execute([
                ':name' => $tool['name'],
                ':description' => $tool['description'],
                ':parameters_schema' => json_encode($tool['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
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
