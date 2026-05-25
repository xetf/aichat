<?php

class ChatToolRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureTable();
        $this->seedDefaults();
    }

    public function listEnabled(): array {
        $stmt = $this->pdo->query("SELECT * FROM chat_tools WHERE enabled = 1 AND status = 'enabled' AND deleted_at IS NULL ORDER BY name ASC");
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function findEnabled(string $name): ?array {
        $stmt = $this->pdo->prepare("SELECT * FROM chat_tools WHERE name = :name AND enabled = 1 AND status = 'enabled' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([':name' => $name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function listAll(): array {
        $stmt = $this->pdo->query("SELECT * FROM chat_tools WHERE deleted_at IS NULL ORDER BY name ASC");
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    private function ensureTable(): void {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_tools (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            title TEXT NOT NULL DEFAULT '',
            description TEXT NOT NULL DEFAULT '',
            parameters_schema TEXT NOT NULL DEFAULT '{}',
            executor_type TEXT NOT NULL DEFAULT 'local',
            executor_config TEXT NOT NULL DEFAULT '{}',
            result_type TEXT NOT NULL DEFAULT 'text',
            is_async INTEGER NOT NULL DEFAULT 0,
            timeout_seconds INTEGER NOT NULL DEFAULT 30,
            enabled INTEGER NOT NULL DEFAULT 1,
            status TEXT NOT NULL DEFAULT 'enabled',
            requires_confirmation INTEGER NOT NULL DEFAULT 0,
            max_context_chars INTEGER NOT NULL DEFAULT 2000,
            summary_policy TEXT NOT NULL DEFAULT 'auto',
            permission_level TEXT NOT NULL DEFAULT 'user',
            cost_level TEXT NOT NULL DEFAULT 'free',
            rate_limit_json TEXT NOT NULL DEFAULT '{}',
            version INTEGER NOT NULL DEFAULT 1,
            metadata TEXT NOT NULL DEFAULT '{}',
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        foreach ([
            'status' => "ALTER TABLE chat_tools ADD COLUMN status TEXT NOT NULL DEFAULT 'enabled'",
            'requires_confirmation' => 'ALTER TABLE chat_tools ADD COLUMN requires_confirmation INTEGER NOT NULL DEFAULT 0',
            'max_context_chars' => 'ALTER TABLE chat_tools ADD COLUMN max_context_chars INTEGER NOT NULL DEFAULT 2000',
            'summary_policy' => "ALTER TABLE chat_tools ADD COLUMN summary_policy TEXT NOT NULL DEFAULT 'auto'",
        ] as $column => $sql) {
            if (!$this->columnExists('chat_tools', $column)) {
                $this->pdo->exec($sql);
            }
        }
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tools_enabled ON chat_tools(enabled, deleted_at, name)');
    }

    private function seedDefaults(): void {
        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT OR IGNORE INTO chat_tools
            (name, title, description, parameters_schema, executor_type, executor_config, result_type, is_async, timeout_seconds, enabled, status, requires_confirmation, max_context_chars, summary_policy, permission_level, cost_level, rate_limit_json, version, metadata, created_at, updated_at)
            VALUES (:name, :title, :description, :parameters_schema, 'local', :executor_config, :result_type, 0, :timeout_seconds, 1, 'enabled', 0, :max_context_chars, 'auto', 'user', :cost_level, '{}', 1, '{}', :created_at, :updated_at)");
        foreach ($this->defaultTools() as $tool) {
            $stmt->execute([
                ':name' => $tool['name'],
                ':title' => $tool['title'],
                ':description' => $tool['description'],
                ':parameters_schema' => json_encode($tool['parameters_schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':executor_config' => json_encode(['handler' => $tool['name']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':result_type' => $tool['result_type'],
                ':timeout_seconds' => $tool['timeout_seconds'],
                ':max_context_chars' => (int)($tool['max_context_chars'] ?? 2000),
                ':cost_level' => $tool['cost_level'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }
    }

    private function defaultTools(): array {
        return [
            [
                'name' => 'get_current_time',
                'title' => '获取当前时间',
                'description' => '获取服务器当前日期、时间和星期信息。',
                'result_type' => 'text',
                'timeout_seconds' => 5,
                'max_context_chars' => 1200,
                'cost_level' => 'free',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'timezone' => ['type' => 'string'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'fetch_url',
                'title' => '读取网页',
                'description' => '安全读取公开 http/https 网页并提取可读文本。',
                'result_type' => 'text',
                'timeout_seconds' => 15,
                'max_context_chars' => 3000,
                'cost_level' => 'network',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'url' => ['type' => 'string'],
                        'max_chars' => ['type' => 'integer'],
                    ],
                    'required' => ['url'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'web_search',
                'title' => '联网搜索',
                'description' => '通过配置的搜索服务查询网页结果。',
                'result_type' => 'json',
                'timeout_seconds' => 15,
                'max_context_chars' => 3000,
                'cost_level' => 'network',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string'],
                        'count' => ['type' => 'integer'],
                    ],
                    'required' => ['query'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'analyze_image',
                'title' => 'Analyze image',
                'description' => 'Analyze a referenced, uploaded, or recent conversation image using the configured vision model. Use this only when the user asks what is in an image, asks for visual critique, comparison, OCR-like reading, or other image understanding. Do not use it as a preparatory step for image editing or image-to-image generation; when the user expects a new or modified image, call edit_image or generate_image with source_image_id so the image bytes go directly to the image model.',
                'result_type' => 'text',
                'timeout_seconds' => 120,
                'max_context_chars' => 2000,
                'cost_level' => 'paid',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'question' => ['type' => 'string', 'description' => 'The user question or analysis request for the image. Preserve intent and do not invent details.'],
                        'source_image_id' => ['type' => 'integer', 'description' => 'Conversation image asset id. Omit only when the user clearly means the referenced, uploaded, or most recent image.'],
                    ],
                    'required' => ['question'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'generate_image',
                'title' => 'Generate image',
                'description' => 'Generate images using the configured image model. Preserve the user intent. You may lightly clarify the prompt, but do not add style, scene, lighting, size, quality, or image count unless the user explicitly asked for it. If the user wants a new image based on an uploaded/referenced image, pass source_image_id when available so the source image is sent directly to the image model; do not call analyze_image first.',
                'result_type' => 'image',
                'timeout_seconds' => 120,
                'max_context_chars' => 1200,
                'cost_level' => 'paid',
                'parameters_schema' => [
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
            [
                'name' => 'edit_image',
                'title' => 'Edit image',
                'description' => 'Edit a recent, referenced, or uploaded conversation image using the configured image editing model. The source image is passed directly to the image model; do not invent details you have not seen. Preserve the user intent and describe only the requested change. Do not call analyze_image first unless the user explicitly asks to understand the image before editing.',
                'result_type' => 'image',
                'timeout_seconds' => 120,
                'max_context_chars' => 1200,
                'cost_level' => 'paid',
                'parameters_schema' => [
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
            [
                'name' => 'propose_memory_change',
                'title' => 'Propose memory change',
                'description' => 'Propose a long-term memory change when the user explicitly asks you to remember something, states a durable preference, gives stable project background, or corrects an existing long-term fact. Existing memories may include memory_id; use target_memory_id with update/rewrite/skip when a similar memory already exists instead of blindly creating a duplicate. High-confidence safe suggestions may be applied automatically by the system. Do not use it for temporary state, one-off tasks, current mood, location, schedule, or facts that are only relevant to this conversation.',
                'result_type' => 'json',
                'timeout_seconds' => 10,
                'max_context_chars' => 1200,
                'cost_level' => 'free',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'action' => ['type' => 'string', 'enum' => ['create', 'update', 'merge', 'rewrite', 'archive', 'skip']],
                        'content' => ['type' => 'string', 'description' => 'Proposed durable memory content or rewrite. Keep it concise and stable.'],
                        'kind' => ['type' => 'string', 'enum' => ['preference', 'fact', 'project', 'instruction', 'other'], 'description' => 'Optional long-term memory kind.'],
                        'reason' => ['type' => 'string', 'description' => 'Why this should or should not become long-term memory.'],
                        'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
                        'target_memory_id' => ['type' => 'integer', 'minimum' => 0],
                        'related_memory_ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer', 'minimum' => 1],
                            'description' => 'Optional related memory ids for duplicate or merge-like suggestions.',
                        ],
                    ],
                    'required' => ['action', 'content', 'reason'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_txt',
                'title' => '生成 TXT 文件',
                'description' => '把给定文本保存为可下载的 TXT 文件。',
                'result_type' => 'file',
                'timeout_seconds' => 10,
                'max_context_chars' => 2000,
                'cost_level' => 'free',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'filename' => ['type' => 'string'],
                        'content' => ['type' => 'string'],
                    ],
                    'required' => ['content'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_markdown',
                'title' => '生成 Markdown 文件',
                'description' => '把给定 Markdown 内容保存为可下载的 MD 文件。',
                'result_type' => 'file',
                'timeout_seconds' => 10,
                'max_context_chars' => 2000,
                'cost_level' => 'free',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'filename' => ['type' => 'string'],
                        'content' => ['type' => 'string'],
                    ],
                    'required' => ['content'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_html',
                'title' => '生成 HTML 文件',
                'description' => '把给定 HTML 内容保存为可下载或预览的 HTML 文件。',
                'result_type' => 'file',
                'timeout_seconds' => 10,
                'max_context_chars' => 2000,
                'cost_level' => 'free',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'filename' => ['type' => 'string'],
                        'content' => ['type' => 'string'],
                    ],
                    'required' => ['content'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_docx',
                'title' => '生成 Word 文档',
                'description' => '把 JSON 文档树编译成可下载的 Word (.docx) 文件。',
                'result_type' => 'file',
                'timeout_seconds' => 20,
                'max_context_chars' => 2000,
                'cost_level' => 'free',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'filename' => ['type' => 'string'],
                        'content' => ['type' => 'string', 'description' => 'JSON 文档树字符串'],
                    ],
                    'required' => ['content'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_xlsx',
                'title' => '生成 Excel 表格',
                'description' => '把 JSON 工作簿树编译成可下载的 Excel (.xlsx) 文件。',
                'result_type' => 'file',
                'timeout_seconds' => 20,
                'max_context_chars' => 2000,
                'cost_level' => 'free',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'filename' => ['type' => 'string'],
                        'content' => ['type' => 'string', 'description' => 'JSON 工作簿树字符串'],
                    ],
                    'required' => ['content'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_pptx',
                'title' => '生成 PowerPoint 演示',
                'description' => '把 JSON 幻灯片树编译成可下载的 PowerPoint (.pptx) 文件。',
                'result_type' => 'file',
                'timeout_seconds' => 20,
                'max_context_chars' => 2000,
                'cost_level' => 'free',
                'parameters_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'filename' => ['type' => 'string'],
                        'content' => ['type' => 'string', 'description' => 'JSON 幻灯片树字符串'],
                    ],
                    'required' => ['content'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    private function hydrate(array $row): array {
        foreach (['parameters_schema', 'executor_config', 'rate_limit_json', 'metadata'] as $key) {
            $decoded = json_decode((string)($row[$key] ?? '{}'), true);
            $row[$key] = is_array($decoded) ? $decoded : [];
        }
        foreach (['id', 'is_async', 'timeout_seconds', 'enabled', 'version', 'requires_confirmation', 'max_context_chars'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int)$row[$key];
            }
        }
        return $row;
    }

    private function columnExists(string $table, string $column): bool {
        $stmt = $this->pdo->query('PRAGMA table_info(' . $table . ')');
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            if ((string)($row['name'] ?? '') === $column) {
                return true;
            }
        }
        return false;
    }
}
