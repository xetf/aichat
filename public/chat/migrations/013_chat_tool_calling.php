<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_tools (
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
            permission_level TEXT NOT NULL DEFAULT 'user',
            cost_level TEXT NOT NULL DEFAULT 'free',
            rate_limit_json TEXT NOT NULL DEFAULT '{}',
            version INTEGER NOT NULL DEFAULT 1,
            metadata TEXT NOT NULL DEFAULT '{}',
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_agent_runs (
            run_id TEXT NOT NULL PRIMARY KEY,
            generation_run_id TEXT NOT NULL DEFAULT '',
            conversation_id INTEGER NOT NULL,
            assistant_message_id INTEGER NOT NULL DEFAULT 0,
            user_id INTEGER NOT NULL,
            skill_name TEXT NOT NULL DEFAULT 'auto',
            status TEXT NOT NULL DEFAULT 'running',
            max_tool_rounds INTEGER NOT NULL DEFAULT 1,
            tool_round_count INTEGER NOT NULL DEFAULT 0,
            error_code TEXT NOT NULL DEFAULT '',
            error_message TEXT NOT NULL DEFAULT '',
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            finished_at TEXT DEFAULT NULL
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_tool_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            agent_run_id TEXT NOT NULL DEFAULT '',
            conversation_id INTEGER NOT NULL,
            assistant_message_id INTEGER NOT NULL DEFAULT 0,
            user_id INTEGER NOT NULL,
            tool_name TEXT NOT NULL,
            executor_type TEXT NOT NULL DEFAULT 'local',
            status TEXT NOT NULL DEFAULT 'pending',
            arguments_json TEXT NOT NULL DEFAULT '{}',
            result_json TEXT NOT NULL DEFAULT '{}',
            error_code TEXT NOT NULL DEFAULT '',
            error_message TEXT NOT NULL DEFAULT '',
            attempt_count INTEGER NOT NULL DEFAULT 1,
            metadata TEXT NOT NULL DEFAULT '{}',
            started_at TEXT DEFAULT NULL,
            finished_at TEXT DEFAULT NULL,
            duration_ms INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_generated_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL,
            message_id INTEGER NOT NULL DEFAULT 0,
            agent_run_id TEXT NOT NULL DEFAULT '',
            tool_run_id INTEGER NOT NULL DEFAULT 0,
            file_name TEXT NOT NULL DEFAULT '',
            file_path TEXT NOT NULL DEFAULT '',
            file_url TEXT NOT NULL DEFAULT '',
            mime_type TEXT NOT NULL DEFAULT '',
            size_bytes INTEGER NOT NULL DEFAULT 0,
            checksum TEXT NOT NULL DEFAULT '',
            visibility TEXT NOT NULL DEFAULT 'private',
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL,
            expires_at TEXT DEFAULT NULL,
            deleted_at TEXT DEFAULT NULL
        )");

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tools_enabled ON chat_tools(enabled, deleted_at, name)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_agent_runs_conversation ON chat_agent_runs(conversation_id, user_id, status, updated_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tool_runs_agent ON chat_tool_runs(agent_run_id, status, updated_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tool_runs_message ON chat_tool_runs(assistant_message_id, user_id, updated_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generated_files_user ON chat_generated_files(user_id, deleted_at, created_at)');

        $now = app_now();
        $stmt = $pdo->prepare("INSERT OR IGNORE INTO chat_tools
            (name, title, description, parameters_schema, executor_type, executor_config, result_type, is_async, timeout_seconds, enabled, permission_level, cost_level, rate_limit_json, version, metadata, created_at, updated_at)
            VALUES (:name, :title, :description, :parameters_schema, 'local', :executor_config, :result_type, 0, :timeout_seconds, 1, 'user', :cost_level, '{}', 1, '{}', :created_at, :updated_at)");
        $stmt->execute([
            ':name' => 'get_current_time',
            ':title' => '获取当前时间',
            ':description' => '获取服务器当前日期、时间和星期信息。',
            ':parameters_schema' => json_encode([
                'type' => 'object',
                'properties' => [
                    'timezone' => ['type' => 'string'],
                ],
                'additionalProperties' => false,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'get_current_time'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':result_type' => 'text',
            ':timeout_seconds' => 5,
            ':cost_level' => 'free',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $stmt->execute([
            ':name' => 'fetch_url',
            ':title' => '读取网页',
            ':description' => '安全读取公开 http/https 网页并提取可读文本。',
            ':parameters_schema' => json_encode([
                'type' => 'object',
                'properties' => [
                    'url' => ['type' => 'string'],
                    'max_chars' => ['type' => 'integer'],
                ],
                'required' => ['url'],
                'additionalProperties' => false,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'fetch_url'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':result_type' => 'text',
            ':timeout_seconds' => 15,
            ':cost_level' => 'network',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $stmt->execute([
            ':name' => 'web_search',
            ':title' => '联网搜索',
            ':description' => '通过配置的搜索服务查询网页结果。',
            ':parameters_schema' => json_encode([
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string'],
                    'count' => ['type' => 'integer'],
                ],
                'required' => ['query'],
                'additionalProperties' => false,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'web_search'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':result_type' => 'json',
            ':timeout_seconds' => 15,
            ':cost_level' => 'network',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        foreach ([
            [
                'name' => 'create_txt',
                'title' => '生成 TXT 文件',
                'description' => '把给定文本保存为可下载的 TXT 文件。',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string']], 'required' => ['content'], 'additionalProperties' => false],
            ],
            [
                'name' => 'create_markdown',
                'title' => '生成 Markdown 文件',
                'description' => '把给定 Markdown 内容保存为可下载的 MD 文件。',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string']], 'required' => ['content'], 'additionalProperties' => false],
            ],
            [
                'name' => 'create_html',
                'title' => '生成 HTML 文件',
                'description' => '把给定 HTML 内容保存为可下载或预览的 HTML 文件。',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string']], 'required' => ['content'], 'additionalProperties' => false],
            ],
        ] as $tool) {
            $stmt->execute([
                ':name' => $tool['name'],
                ':title' => $tool['title'],
                ':description' => $tool['description'],
                ':parameters_schema' => json_encode($tool['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':executor_config' => json_encode(['handler' => $tool['name']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':result_type' => 'file',
                ':timeout_seconds' => 10,
                ':cost_level' => 'free',
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }

        $insertSetting = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        $insertSetting->execute([':key' => 'chat.tools_enabled', ':value' => 'true', ':type' => 'boolean']);
        $insertSetting->execute([':key' => 'chat.tools_max_rounds', ':value' => '1', ':type' => 'integer']);
        $insertSetting->execute([':key' => 'chat.tool_planner_enabled', ':value' => 'true', ':type' => 'boolean']);
        $insertSetting->execute([':key' => 'chat.tool_planner_max_calls', ':value' => '3', ':type' => 'integer']);
        $insertSetting->execute([':key' => 'chat.web_search_provider', ':value' => '', ':type' => 'string']);
        $insertSetting->execute([':key' => 'chat.web_search_api_key', ':value' => '', ':type' => 'string']);
        $insertSetting->execute([':key' => 'chat.web_search_endpoint', ':value' => '', ':type' => 'string']);
        $insertSetting->execute([':key' => 'chat.web_search_count', ':value' => '5', ':type' => 'integer']);
        $insertSetting->execute([':key' => 'chat.web_search_timeout', ':value' => '20', ':type' => 'integer']);
        $insertSetting->execute([':key' => 'chat.web_search_adapter', ':value' => '{}', ':type' => 'string']);
    }
};
