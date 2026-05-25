<?php

require_once __DIR__ . '/ChatProviderEndpointResolver.php';

class ChatDatabase {
    private static ?self $instance = null;
    private PDO $pdo;

    private function __construct() {
        $dataDir = APP_PRIVATE_ROOT . '/data';
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0755, true);
        }

        $dbPath = $dataDir . '/chat.sqlite';
        $this->pdo = new PDO('sqlite:' . $dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->migrate();
    }

    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getPDO(): PDO {
        return $this->pdo;
    }

    private function migrate(): void {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name TEXT NOT NULL UNIQUE,
            executed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL DEFAULT '新对话',
            system_prompt TEXT NOT NULL DEFAULT '',
            summary TEXT NOT NULL DEFAULT '',
            summary_message_id INTEGER NOT NULL DEFAULT 0,
            summary_covered_start_at TEXT DEFAULT NULL,
            summary_covered_end_at TEXT DEFAULT NULL,
            summary_updated_at TEXT DEFAULT NULL,
            memory_enabled INTEGER NOT NULL DEFAULT 1,
            pinned INTEGER NOT NULL DEFAULT 0,
            archived INTEGER NOT NULL DEFAULT 0,
            archive_category_id INTEGER NOT NULL DEFAULT 0,
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        if (!$this->columnExists('chat_conversations', 'summary_message_id')) {
            $this->pdo->exec("ALTER TABLE chat_conversations ADD COLUMN summary_message_id INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_conversations', 'summary_covered_start_at')) {
            $this->pdo->exec("ALTER TABLE chat_conversations ADD COLUMN summary_covered_start_at TEXT DEFAULT NULL");
        }
        if (!$this->columnExists('chat_conversations', 'summary_covered_end_at')) {
            $this->pdo->exec("ALTER TABLE chat_conversations ADD COLUMN summary_covered_end_at TEXT DEFAULT NULL");
        }
        try {
            $this->pdo->exec("UPDATE chat_conversations
                SET summary_covered_start_at = created_at
                WHERE summary <> '' AND summary_covered_start_at IS NULL");
            $this->pdo->exec("UPDATE chat_conversations
                SET summary_covered_end_at = (
                    SELECT m.created_at
                    FROM chat_messages m
                    WHERE m.id = chat_conversations.summary_message_id
                      AND m.conversation_id = chat_conversations.id
                      AND m.user_id = chat_conversations.user_id
                    LIMIT 1
                )
                WHERE summary <> '' AND summary_covered_end_at IS NULL AND summary_message_id > 0");
            $this->pdo->exec("UPDATE chat_conversations
                SET summary_covered_end_at = summary_updated_at
                WHERE summary <> '' AND summary_covered_end_at IS NULL AND summary_updated_at IS NOT NULL");
        } catch (Throwable $e) {}
        if (!$this->columnExists('chat_conversations', 'summary_updated_at')) {
            $this->pdo->exec("ALTER TABLE chat_conversations ADD COLUMN summary_updated_at TEXT DEFAULT NULL");
        }
        if (!$this->columnExists('chat_conversations', 'archive_category_id')) {
            $this->pdo->exec("ALTER TABLE chat_conversations ADD COLUMN archive_category_id INTEGER NOT NULL DEFAULT 0");
        }

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_archive_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            name TEXT NOT NULL COLLATE NOCASE,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE(user_id, name)
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            conversation_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            role TEXT NOT NULL CHECK(role IN ('system', 'user', 'assistant', 'tool')),
            content TEXT NOT NULL DEFAULT '',
            reasoning_content TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'completed' CHECK(status IN ('streaming', 'completed', 'failed', 'cancelled')),
            token_count INTEGER NOT NULL DEFAULT 0,
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY(conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE
        )");
        if (!$this->columnExists('chat_messages', 'attachments')) {
            $this->pdo->exec("ALTER TABLE chat_messages ADD COLUMN attachments TEXT NOT NULL DEFAULT '[]'");
        }
        if (!$this->columnExists('chat_messages', 'version_group_id')) {
            $this->pdo->exec("ALTER TABLE chat_messages ADD COLUMN version_group_id INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_messages', 'version_index')) {
            $this->pdo->exec("ALTER TABLE chat_messages ADD COLUMN version_index INTEGER NOT NULL DEFAULT 1");
        }
        if (!$this->columnExists('chat_messages', 'is_active_version')) {
            $this->pdo->exec("ALTER TABLE chat_messages ADD COLUMN is_active_version INTEGER NOT NULL DEFAULT 1");
        }
        if (!$this->columnExists('chat_messages', 'parent_user_message_id')) {
            $this->pdo->exec("ALTER TABLE chat_messages ADD COLUMN parent_user_message_id INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_messages', 'sort_order')) {
            $this->pdo->exec("ALTER TABLE chat_messages ADD COLUMN sort_order REAL NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_messages', 'deleted_at')) {
            $this->pdo->exec("ALTER TABLE chat_messages ADD COLUMN deleted_at TEXT DEFAULT NULL");
        }
        $this->pdo->exec("UPDATE chat_messages SET version_group_id = id WHERE version_group_id = 0");
        $this->pdo->exec("UPDATE chat_messages SET sort_order = id * 10 WHERE sort_order = 0");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_settings (
            setting_key TEXT NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL DEFAULT '',
            value_type TEXT NOT NULL DEFAULT 'string',
            updated_by INTEGER DEFAULT NULL,
            updated_at TEXT DEFAULT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_ai_provider (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            vendor_id INTEGER NOT NULL DEFAULT 0,
            name TEXT NOT NULL DEFAULT '聊天模型',
            provider_type TEXT NOT NULL DEFAULT 'openai_compatible',
            base_url TEXT NOT NULL DEFAULT '',
            endpoint_path TEXT NOT NULL DEFAULT '/v1/chat/completions',
            api_key TEXT NOT NULL DEFAULT '',
            model TEXT NOT NULL DEFAULT '',
            extra_params TEXT NOT NULL DEFAULT '{}',
            extra_headers TEXT NOT NULL DEFAULT '{}',
            reasoning_effort TEXT NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            is_default INTEGER NOT NULL DEFAULT 0,
            is_visible INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            frontend_sort_order INTEGER NOT NULL DEFAULT 0,
            capabilities TEXT NOT NULL DEFAULT '{}',
            context_window INTEGER NOT NULL DEFAULT 0,
            max_output_tokens INTEGER NOT NULL DEFAULT 0,
            icon TEXT NOT NULL DEFAULT '',
            description TEXT NOT NULL DEFAULT '',
            updated_by INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        $this->ensureProviderGroupingSchema();

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_usage_totals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER,
            call_type TEXT NOT NULL,
            call_count INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL,
            UNIQUE(user_id, call_type)
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_usage_daily (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            stat_date TEXT NOT NULL,
            user_id INTEGER,
            call_type TEXT NOT NULL,
            call_count INTEGER NOT NULL DEFAULT 0,
            UNIQUE(stat_date, user_id, call_type)
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_usage_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            stat_date TEXT NOT NULL,
            user_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL DEFAULT 0,
            message_id INTEGER NOT NULL DEFAULT 0,
            provider_id INTEGER NOT NULL DEFAULT 0,
            provider_name TEXT NOT NULL DEFAULT '',
            provider_type TEXT NOT NULL DEFAULT '',
            model TEXT NOT NULL DEFAULT '',
            call_type TEXT NOT NULL DEFAULT 'chat',
            status TEXT NOT NULL DEFAULT 'completed',
            prompt_tokens INTEGER NOT NULL DEFAULT 0,
            completion_tokens INTEGER NOT NULL DEFAULT 0,
            total_tokens INTEGER NOT NULL DEFAULT 0,
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_generation_runs (
            run_id TEXT NOT NULL PRIMARY KEY,
            conversation_id INTEGER NOT NULL,
            assistant_message_id INTEGER DEFAULT NULL,
            user_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'running' CHECK(status IN ('running', 'stopping', 'stopped', 'completed', 'failed')),
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        if (!$this->columnExists('chat_generation_runs', 'metadata')) {
            $this->pdo->exec("ALTER TABLE chat_generation_runs ADD COLUMN metadata TEXT NOT NULL DEFAULT '{}'");
        }

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_memories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            content TEXT NOT NULL,
            source TEXT NOT NULL DEFAULT 'manual',
            memory_type TEXT NOT NULL DEFAULT 'other',
            confidence REAL NOT NULL DEFAULT 0.7,
            expires_at TEXT DEFAULT NULL,
            enabled INTEGER NOT NULL DEFAULT 1,
            governance_status TEXT NOT NULL DEFAULT 'classified',
            governance_reason TEXT NOT NULL DEFAULT '',
            governance_evidence TEXT NOT NULL DEFAULT '',
            governance_model TEXT NOT NULL DEFAULT '',
            governance_updated_at TEXT DEFAULT NULL,
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_summary_chunks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            conversation_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            start_message_id INTEGER NOT NULL DEFAULT 0,
            end_message_id INTEGER NOT NULL DEFAULT 0,
            covered_start_at TEXT DEFAULT NULL,
            covered_end_at TEXT DEFAULT NULL,
            summary TEXT NOT NULL DEFAULT '',
            prompt_version TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            UNIQUE(conversation_id, user_id, start_message_id, end_message_id)
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_global_system_prompts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL DEFAULT '',
            content TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_image_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL,
            message_id INTEGER NOT NULL,
            role TEXT NOT NULL DEFAULT '',
            source TEXT NOT NULL DEFAULT '',
            original_name TEXT NOT NULL DEFAULT '',
            mime TEXT NOT NULL DEFAULT 'image/png',
            ext TEXT NOT NULL DEFAULT 'png',
            size_bytes INTEGER NOT NULL DEFAULT 0,
            width INTEGER NOT NULL DEFAULT 0,
            height INTEGER NOT NULL DEFAULT 0,
            sha256 TEXT NOT NULL DEFAULT '',
            relative_path TEXT NOT NULL DEFAULT '',
            public_token TEXT NOT NULL DEFAULT '',
            remote_url TEXT NOT NULL DEFAULT '',
            revised_prompt TEXT NOT NULL DEFAULT '',
            metadata TEXT NOT NULL DEFAULT '{}',
            deleted_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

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

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_agent_runs (
            run_id TEXT NOT NULL PRIMARY KEY,
            generation_run_id TEXT NOT NULL DEFAULT '',
            conversation_id INTEGER NOT NULL,
            assistant_message_id INTEGER NOT NULL DEFAULT 0,
            user_id INTEGER NOT NULL,
            skill_name TEXT NOT NULL DEFAULT 'auto',
            status TEXT NOT NULL DEFAULT 'running',
            max_tool_rounds INTEGER NOT NULL DEFAULT 1,
            max_tool_calls INTEGER NOT NULL DEFAULT 6,
            total_timeout_seconds INTEGER NOT NULL DEFAULT 90,
            tool_round_count INTEGER NOT NULL DEFAULT 0,
            error_code TEXT NOT NULL DEFAULT '',
            error_message TEXT NOT NULL DEFAULT '',
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            finished_at TEXT DEFAULT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_tool_runs (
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
            result_summary TEXT NOT NULL DEFAULT '',
            file_id INTEGER NOT NULL DEFAULT 0,
            context_injected INTEGER NOT NULL DEFAULT 0,
            context_chars INTEGER NOT NULL DEFAULT 0,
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

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_generated_files (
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

        // 008_memory_enhancements 兜底：旧库补字段，免去手动跑迁移
        if (!$this->columnExists('chat_memories', 'category')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN category TEXT NOT NULL DEFAULT ''");
        }
        if (!$this->columnExists('chat_memories', 'weight')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN weight INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_memories', 'origin')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN origin TEXT NOT NULL DEFAULT ''");
            try {
                $this->pdo->exec("UPDATE chat_memories SET origin = COALESCE(NULLIF(source, ''), 'manual') WHERE origin = ''");
            } catch (Throwable $e) {}
        }
        if (!$this->columnExists('chat_memories', 'tokens')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN tokens INTEGER NOT NULL DEFAULT 0");
            try {
                $this->pdo->exec("UPDATE chat_memories SET tokens = MAX(1, CAST(LENGTH(content) / 4 AS INTEGER)) WHERE tokens = 0");
            } catch (Throwable $e) {}
        }
        if (!$this->columnExists('chat_memories', 'memory_type')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN memory_type TEXT NOT NULL DEFAULT 'other'");
        }
        if (!$this->columnExists('chat_memories', 'confidence')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN confidence REAL NOT NULL DEFAULT 0.7");
        }
        if (!$this->columnExists('chat_memories', 'expires_at')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN expires_at TEXT DEFAULT NULL");
        }
        if (!$this->columnExists('chat_memories', 'subject_key')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN subject_key TEXT NOT NULL DEFAULT ''");
        }
        if (!$this->columnExists('chat_memories', 'stale_policy')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN stale_policy TEXT NOT NULL DEFAULT ''");
        }
        if (!$this->columnExists('chat_memories', 'observed_at')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN observed_at TEXT DEFAULT NULL");
        }
        if (!$this->columnExists('chat_memories', 'superseded_by_id')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN superseded_by_id INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_memories', 'superseded_at')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN superseded_at TEXT DEFAULT NULL");
        }
        if (!$this->columnExists('chat_memories', 'governance_status')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN governance_status TEXT NOT NULL DEFAULT 'classified'");
        }
        if (!$this->columnExists('chat_memories', 'governance_reason')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN governance_reason TEXT NOT NULL DEFAULT ''");
        }
        if (!$this->columnExists('chat_memories', 'governance_evidence')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN governance_evidence TEXT NOT NULL DEFAULT ''");
        }
        if (!$this->columnExists('chat_memories', 'governance_model')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN governance_model TEXT NOT NULL DEFAULT ''");
        }
        if (!$this->columnExists('chat_memories', 'governance_updated_at')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN governance_updated_at TEXT DEFAULT NULL");
        }
        try {
            $this->pdo->exec("UPDATE chat_memories
                SET memory_type = CASE
                    WHEN category LIKE '%偏好%' OR content LIKE '%偏好%' OR content LIKE '%喜欢%' OR content LIKE '%风格%' THEN 'preference'
                    WHEN category LIKE '%项目%' OR content LIKE '%项目%' OR content LIKE '%代码库%' OR content LIKE '%系统%' THEN 'project'
                    WHEN content LIKE '%今天%' OR content LIKE '%刚才%' OR content LIKE '%现在%' OR content LIKE '%正在%' OR content LIKE '%马上%' OR content LIKE '%心情%' OR content LIKE '%上课%' OR content LIKE '%下课%' OR content LIKE '%开会%' OR content LIKE '%在家%' OR content LIKE '%回家%' OR content LIKE '%到家%' OR content LIKE '%在学校%' OR content LIKE '%在公司%' OR content LIKE '%有空%' OR content LIKE '%没空%' THEN 'temporary_state'
                    WHEN category LIKE '%事实%' OR content LIKE '%使用%' OR content LIKE '%设备%' THEN 'stable_fact'
                    ELSE memory_type
                END
                WHERE memory_type = '' OR memory_type = 'other'");
            $this->pdo->exec("UPDATE chat_memories
                SET expires_at = datetime(updated_at, '+1 day')
                WHERE memory_type = 'temporary_state' AND (expires_at IS NULL OR expires_at = '')");
            $this->pdo->exec("UPDATE chat_memories
                SET stale_policy = CASE
                    WHEN memory_type = 'temporary_state' THEN COALESCE(NULLIF(stale_policy, ''), 'ttl_24h')
                    ELSE COALESCE(NULLIF(stale_policy, ''), 'stable')
                END
                WHERE stale_policy = ''");
            $this->pdo->exec("UPDATE chat_memories
                SET observed_at = COALESCE(NULLIF(observed_at, ''), NULLIF(created_at, ''), updated_at)
                WHERE observed_at IS NULL OR observed_at = ''");
            $this->pdo->exec("UPDATE chat_memories
                SET subject_key = CASE
                    WHEN content LIKE '%心情%' OR content LIKE '%情绪%' OR content LIKE '%难过%' OR content LIKE '%开心%' OR content LIKE '%焦虑%' OR content LIKE '%累%' THEN 'mood'
                    WHEN content LIKE '%在路上%' OR content LIKE '%在家%' OR content LIKE '%到家%' OR content LIKE '%回家%' OR content LIKE '%在学校%' OR content LIKE '%到学校%' OR content LIKE '%回学校%' OR content LIKE '%返校%' OR content LIKE '%在公司%' OR content LIKE '%到公司%' OR content LIKE '%回公司%' OR content LIKE '%在办公室%' OR content LIKE '%回办公室%' OR content LIKE '%在宿舍%' OR content LIKE '%回宿舍%' OR content LIKE '%位置%' OR content LIKE '%地点%' THEN 'location'
                    WHEN content LIKE '%有空%' OR content LIKE '%没空%' OR content LIKE '%很忙%' OR content LIKE '%不方便%' OR content LIKE '%方便%' THEN 'availability'
                    WHEN content LIKE '%正在%' OR content LIKE '%现在%' OR content LIKE '%刚才%' OR content LIKE '%马上%' OR content LIKE '%上课%' OR content LIKE '%下课%' OR content LIKE '%开会%' THEN 'current_activity'
                    WHEN content LIKE '%考试%' OR content LIKE '%面试%' OR content LIKE '%预约%' OR content LIKE '%日程%' OR content LIKE '%计划%' THEN 'schedule'
                    WHEN memory_type = 'preference' AND (content LIKE '%回答%' OR content LIKE '%回复%' OR content LIKE '%简洁%' OR content LIKE '%详细%' OR content LIKE '%中文%' OR content LIKE '%英文%' OR content LIKE '%风格%') THEN 'preference.answer_style'
                    ELSE subject_key
                END
                WHERE subject_key = ''");
        } catch (Throwable $e) {}

        // 009_extractor_and_embedding 兜底：旧库补 embedding 相关字段
        if (!$this->columnExists('chat_memories', 'embedding')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN embedding BLOB DEFAULT NULL");
        }
        if (!$this->columnExists('chat_memories', 'embedding_model')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN embedding_model TEXT NOT NULL DEFAULT ''");
        }
        if (!$this->columnExists('chat_memories', 'embedding_dim')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN embedding_dim INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_memories', 'embedding_updated_at')) {
            $this->pdo->exec("ALTER TABLE chat_memories ADD COLUMN embedding_updated_at TEXT DEFAULT NULL");
        }

        // 010_auto_memory 兜底：旧库补「自动记忆扫描游标」
        if (!$this->columnExists('chat_conversations', 'last_auto_memory_message_id')) {
            $this->pdo->exec("ALTER TABLE chat_conversations ADD COLUMN last_auto_memory_message_id INTEGER NOT NULL DEFAULT 0");
        }

        $this->ensureAgentToolingSchema();

        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_conversations_user_updated ON chat_conversations(user_id, deleted_at, archived, pinned, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_conversations_archive_category ON chat_conversations(user_id, archived, archive_category_id, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_archive_categories_user ON chat_archive_categories(user_id, name)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_conversation_id ON chat_messages(conversation_id, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_user_id ON chat_messages(user_id, created_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_user_role_updated ON chat_messages(user_id, role, deleted_at, updated_at, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_active_order ON chat_messages(conversation_id, user_id, deleted_at, sort_order, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_version_group ON chat_messages(user_id, conversation_id, version_group_id, version_index)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_parent_user ON chat_messages(parent_user_message_id, user_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_daily_user ON chat_usage_daily(user_id, stat_date)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_totals_user ON chat_usage_totals(user_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_date_user ON chat_usage_events(stat_date, user_id, created_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_model ON chat_usage_events(stat_date, model, provider_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_created ON chat_usage_events(created_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_vendor_sort ON chat_ai_vendor(sort_order, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_vendor_base_url ON chat_ai_vendor(base_url)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_provider_vendor_sort ON chat_ai_provider(vendor_id, sort_order, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_provider_frontend_sort ON chat_ai_provider(frontend_sort_order, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_user_model_visibility_user ON chat_user_model_visibility(user_id, scope_type, scope_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generation_runs_user_status ON chat_generation_runs(user_id, status, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generation_runs_conversation ON chat_generation_runs(conversation_id, user_id, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_enabled ON chat_memories(user_id, enabled, deleted_at, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_embedding ON chat_memories(user_id, enabled, deleted_at, embedding_model)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_type_expiry ON chat_memories(user_id, enabled, deleted_at, memory_type, expires_at, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_subject ON chat_memories(user_id, enabled, deleted_at, subject_key, superseded_by_id, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_governed_context ON chat_memories(user_id, enabled, deleted_at, superseded_by_id, confidence, expires_at, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_governance ON chat_memories(user_id, enabled, deleted_at, governance_status, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_global_prompts_user_order ON chat_global_system_prompts(user_id, enabled, deleted_at, sort_order, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_summary_chunks_conversation ON chat_summary_chunks(conversation_id, user_id, end_message_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_image_assets_user ON chat_image_assets(user_id, deleted_at, created_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_image_assets_message ON chat_image_assets(message_id, user_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_image_assets_sha ON chat_image_assets(user_id, sha256)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tools_enabled ON chat_tools(enabled, deleted_at, name)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_agent_runs_conversation ON chat_agent_runs(conversation_id, user_id, status, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tool_runs_agent ON chat_tool_runs(agent_run_id, status, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tool_runs_message ON chat_tool_runs(assistant_message_id, user_id, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generated_files_user ON chat_generated_files(user_id, deleted_at, created_at)');

        $insert = $this->pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        foreach ([
            ['chat.enabled', 'true', 'boolean'],
            ['chat.entry_visible', 'true', 'boolean'],
            ['chat.daily_user_limit', '50', 'integer'],
            ['chat.recent_context_limit', '20', 'integer'],
            ['chat.summary_enabled', 'true', 'boolean'],
            ['chat.summary_trigger_messages', '30', 'integer'],
            ['chat.summary_trigger_tokens', '8000', 'integer'],
            ['chat.summary_chunk_context_limit', '3', 'integer'],
            ['chat.memory_enabled', 'true', 'boolean'],
            ['chat.memory_v2_enabled', 'false', 'boolean'],
            ['chat.memory_v2_read_enabled', 'false', 'boolean'],
            ['chat.memory_v2_write_enabled', 'false', 'boolean'],
            ['chat.memory_v2_review_threshold', '0.5', 'float'],
            ['chat.memory_v2_auto_apply_threshold', '0.88', 'float'],
            ['chat.memory_v2_cleanup_max_rounds', '3', 'integer'],
            ['chat.memory_v2_cleanup_strong_threshold', '0.92', 'float'],
            ['chat.memory_v2_cleanup_medium_threshold', '0.82', 'float'],
            ['chat.memory_v2_cleanup_cluster_limit', '8', 'integer'],
            ['chat.memory_limit', '20', 'integer'],
            ['chat.memory_provider_id', '0', 'integer'],
            ['chat.memory_extractor_max_chars', '200000', 'integer'],
            ['chat.embedding_provider_id', '0', 'integer'],
            ['chat.embedding_top_k', '8', 'integer'],
            ['chat.auto_memory_enabled', 'true', 'boolean'],
            ['chat.auto_memory_min_new_messages', '6', 'integer'],
            ['chat.auto_memory_max_items_per_run', '5', 'integer'],
            ['chat.auto_memory_quiet_seconds', '0', 'integer'],
            ['chat.tools_enabled', 'true', 'boolean'],
            ['chat.tools_max_rounds', '1', 'integer'],
            ['chat.tool_planner_enabled', 'true', 'boolean'],
            ['chat.tool_planner_max_calls', '3', 'integer'],
            ['chat.agent_enabled', 'false', 'boolean'],
            ['chat.agent_max_tool_calls', '6', 'integer'],
            ['chat.agent_total_timeout_seconds', '90', 'integer'],
            ['chat.agent_duplicate_call_limit', '1', 'integer'],
            ['chat.agent_retry_count', '1', 'integer'],
            ['chat.agent_tool_context_chars', '2000', 'integer'],
            ['chat.agent_single_tool_timeout_seconds', '10', 'integer'],
            ['chat.image_tool_enabled', 'false', 'boolean'],
            ['chat.image_tool_analyze_provider_id', '0', 'integer'],
            ['chat.image_tool_generate_provider_id', '0', 'integer'],
            ['chat.image_tool_edit_provider_id', '0', 'integer'],
            ['chat.image_tool_edit_provider_mode', 'generate', 'string'],
            ['chat.image_tool_default_size', '1024x1024', 'string'],
            ['chat.image_tool_default_quality', 'standard', 'string'],
            ['chat.image_tool_max_count', '1', 'integer'],
            ['chat.image_tool_timeout_seconds', '120', 'integer'],
            ['chat.http_tool_block_private_ips', 'true', 'boolean'],
            ['chat.http_tool_port_allowlist', '80,443', 'string'],
            ['chat.http_tool_timeout_seconds', '10', 'integer'],
            ['chat.http_tool_max_response_bytes', '5242880', 'integer'],
            ['chat.http_tool_allow_redirects', 'false', 'boolean'],
            ['chat.http_tool_max_redirects', '0', 'integer'],
            ['chat.web_search_provider', '', 'string'],
            ['chat.web_search_api_key', '', 'string'],
            ['chat.web_search_endpoint', '', 'string'],
            ['chat.web_search_count', '5', 'integer'],
            ['chat.web_search_timeout', '20', 'integer'],
            ['chat.web_search_adapter', '{}', 'string'],
        ] as $setting) {
            $insert->execute([':key' => $setting[0], ':value' => $setting[1], ':type' => $setting[2]]);
        }

        $toolInsert = $this->pdo->prepare("INSERT OR IGNORE INTO chat_tools
            (name, title, description, parameters_schema, executor_type, executor_config, result_type, is_async, timeout_seconds, enabled, status, requires_confirmation, max_context_chars, summary_policy, permission_level, cost_level, rate_limit_json, version, metadata, created_at, updated_at)
            VALUES (:name, :title, :description, :parameters_schema, 'local', :executor_config, :result_type, 0, :timeout_seconds, 1, 'enabled', 0, :max_context_chars, 'auto', 'user', :cost_level, '{}', 1, '{}', :created_at, :updated_at)");
        $now = app_now();
        $toolInsert->execute([
            ':name' => 'get_current_time',
            ':title' => '获取当前时间',
            ':description' => '获取服务器当前日期、时间和星期信息。',
            ':parameters_schema' => json_encode(['type' => 'object', 'properties' => ['timezone' => ['type' => 'string']], 'additionalProperties' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'get_current_time'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':result_type' => 'text',
            ':timeout_seconds' => 5,
            ':max_context_chars' => 1200,
            ':cost_level' => 'free',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $toolInsert->execute([
            ':name' => 'fetch_url',
            ':title' => '读取网页',
            ':description' => '安全读取公开 http/https 网页并提取可读文本。',
            ':parameters_schema' => json_encode(['type' => 'object', 'properties' => ['url' => ['type' => 'string'], 'max_chars' => ['type' => 'integer']], 'required' => ['url'], 'additionalProperties' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'fetch_url'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':result_type' => 'text',
            ':timeout_seconds' => 15,
            ':max_context_chars' => 3000,
            ':cost_level' => 'network',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $toolInsert->execute([
            ':name' => 'web_search',
            ':title' => '联网搜索',
            ':description' => '通过配置的搜索服务查询网页结果。',
            ':parameters_schema' => json_encode(['type' => 'object', 'properties' => ['query' => ['type' => 'string'], 'count' => ['type' => 'integer']], 'required' => ['query'], 'additionalProperties' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'web_search'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':result_type' => 'json',
            ':timeout_seconds' => 15,
            ':max_context_chars' => 3000,
            ':cost_level' => 'network',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $toolInsert->execute([
            ':name' => 'propose_memory_change',
            ':title' => 'Propose memory change',
            ':description' => 'Propose a reviewable long-term memory change. Use only for durable facts, preferences, project context, or explicit remember requests; do not use for temporary state.',
            ':parameters_schema' => json_encode([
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
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':executor_config' => json_encode(['handler' => 'propose_memory_change'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':result_type' => 'json',
            ':timeout_seconds' => 10,
            ':max_context_chars' => 1200,
            ':cost_level' => 'free',
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        foreach ([
            [
                'name' => 'create_txt',
                'title' => '生成 TXT 文件',
                'description' => '把给定文本保存为可下载的 TXT 文件。',
                'type' => 'file',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string']], 'required' => ['content'], 'additionalProperties' => false],
            ],
            [
                'name' => 'create_markdown',
                'title' => '生成 Markdown 文件',
                'description' => '把给定 Markdown 内容保存为可下载的 MD 文件。',
                'type' => 'file',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string']], 'required' => ['content'], 'additionalProperties' => false],
            ],
            [
                'name' => 'create_html',
                'title' => '生成 HTML 文件',
                'description' => '把给定 HTML 内容保存为可下载或预览的 HTML 文件。',
                'type' => 'file',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string']], 'required' => ['content'], 'additionalProperties' => false],
            ],
            [
                'name' => 'create_docx',
                'title' => '生成 Word 文档',
                'description' => '把 JSON 文档树编译成可下载的 Word (.docx) 文件，由后端 PhpWord 渲染。',
                'type' => 'file',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string', 'description' => 'JSON 文档树字符串']], 'required' => ['content'], 'additionalProperties' => false],
            ],
            [
                'name' => 'create_xlsx',
                'title' => '生成 Excel 表格',
                'description' => '把 JSON 工作簿树编译成可下载的 Excel (.xlsx) 文件，由后端 PhpSpreadsheet 渲染，含表头样式、数字格式、合计公式、冻结首行。',
                'type' => 'file',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string', 'description' => 'JSON 工作簿树字符串']], 'required' => ['content'], 'additionalProperties' => false],
            ],
            [
                'name' => 'create_pptx',
                'title' => '生成 PowerPoint 演示稿',
                'description' => '把 JSON 幻灯片树编译成可下载的 PowerPoint (.pptx) 文件，由后端 PhpPresentation 渲染，含 10 套主题色板、8 种版式。',
                'type' => 'file',
                'schema' => ['type' => 'object', 'properties' => ['filename' => ['type' => 'string'], 'content' => ['type' => 'string', 'description' => 'JSON 幻灯片树字符串']], 'required' => ['content'], 'additionalProperties' => false],
            ],
        ] as $tool) {
            $toolInsert->execute([
                ':name' => $tool['name'],
                ':title' => $tool['title'],
                ':description' => $tool['description'],
                ':parameters_schema' => json_encode($tool['schema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':executor_config' => json_encode(['handler' => $tool['name']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':result_type' => $tool['type'],
                ':timeout_seconds' => 10,
                ':max_context_chars' => 2000,
                ':cost_level' => 'free',
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }

        $migrationInsert = $this->pdo->prepare('INSERT OR IGNORE INTO chat_schema_migrations (migration_name, executed_at) VALUES (:name, :executed_at)');
        $migrationInsert->execute([':name' => '001_create_chat_schema', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '002_add_generation_runs', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '003_add_summary_memory', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '004_add_long_term_memories', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '008_memory_enhancements', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '009_extractor_and_embedding', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '010_auto_memory', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '011_chat_image_assets', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '012_message_versions_and_references', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '013_chat_tool_calling', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '014_add_office_tools', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '015_chat_usage_events', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '016_add_generation_run_metadata', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '017_add_global_system_prompts', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '019_summary_time_metadata', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '020_context_governance', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '021_memory_governance', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '022_memory_provisional_governance', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '023_memory_governance_reason', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '024_vendor_model_visibility', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '025_provider_frontend_sort_order', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '026_model_visibility_allowlist', ':executed_at' => app_now()]);
        $migrationInsert->execute([':name' => '027_agent_tooling', ':executed_at' => app_now()]);
    }

    private function ensureAgentToolingSchema(): void {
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

        foreach ([
            'max_tool_calls' => 'ALTER TABLE chat_agent_runs ADD COLUMN max_tool_calls INTEGER NOT NULL DEFAULT 6',
            'total_timeout_seconds' => 'ALTER TABLE chat_agent_runs ADD COLUMN total_timeout_seconds INTEGER NOT NULL DEFAULT 90',
        ] as $column => $sql) {
            if (!$this->columnExists('chat_agent_runs', $column)) {
                $this->pdo->exec($sql);
            }
        }

        foreach ([
            'result_summary' => "ALTER TABLE chat_tool_runs ADD COLUMN result_summary TEXT NOT NULL DEFAULT ''",
            'file_id' => 'ALTER TABLE chat_tool_runs ADD COLUMN file_id INTEGER NOT NULL DEFAULT 0',
            'context_injected' => 'ALTER TABLE chat_tool_runs ADD COLUMN context_injected INTEGER NOT NULL DEFAULT 0',
            'context_chars' => 'ALTER TABLE chat_tool_runs ADD COLUMN context_chars INTEGER NOT NULL DEFAULT 0',
        ] as $column => $sql) {
            if (!$this->columnExists('chat_tool_runs', $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec("UPDATE chat_tools SET status = 'enabled' WHERE status IS NULL OR status = ''");
        $this->pdo->exec("UPDATE chat_tools SET max_context_chars = 2000 WHERE max_context_chars IS NULL OR max_context_chars <= 0");
        $this->pdo->exec("UPDATE chat_tools SET summary_policy = 'auto' WHERE summary_policy IS NULL OR summary_policy = ''");
    }

    private function ensureProviderGroupingSchema(): void {
        $this->rebuildLegacySingleProviderTableIfNeeded();

        foreach ([
            'vendor_id' => "ALTER TABLE chat_ai_provider ADD COLUMN vendor_id INTEGER NOT NULL DEFAULT 0",
            'is_default' => "ALTER TABLE chat_ai_provider ADD COLUMN is_default INTEGER NOT NULL DEFAULT 0",
            'is_visible' => "ALTER TABLE chat_ai_provider ADD COLUMN is_visible INTEGER NOT NULL DEFAULT 1",
            'sort_order' => "ALTER TABLE chat_ai_provider ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0",
            'frontend_sort_order' => "ALTER TABLE chat_ai_provider ADD COLUMN frontend_sort_order INTEGER NOT NULL DEFAULT 0",
            'endpoint_path' => "ALTER TABLE chat_ai_provider ADD COLUMN endpoint_path TEXT NOT NULL DEFAULT '/v1/chat/completions'",
            'capabilities' => "ALTER TABLE chat_ai_provider ADD COLUMN capabilities TEXT NOT NULL DEFAULT '{}'",
            'context_window' => "ALTER TABLE chat_ai_provider ADD COLUMN context_window INTEGER NOT NULL DEFAULT 0",
            'max_output_tokens' => "ALTER TABLE chat_ai_provider ADD COLUMN max_output_tokens INTEGER NOT NULL DEFAULT 0",
            'icon' => "ALTER TABLE chat_ai_provider ADD COLUMN icon TEXT NOT NULL DEFAULT ''",
            'description' => "ALTER TABLE chat_ai_provider ADD COLUMN description TEXT NOT NULL DEFAULT ''",
        ] as $column => $sql) {
            if (!$this->columnExists('chat_ai_provider', $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_ai_vendor (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL DEFAULT '',
            provider_type TEXT NOT NULL DEFAULT 'openai_compatible',
            base_url TEXT NOT NULL DEFAULT '',
            api_key TEXT NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            is_visible INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            updated_by INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_user_model_visibility (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            scope_type TEXT NOT NULL CHECK(scope_type IN ('vendor', 'model')),
            scope_id INTEGER NOT NULL,
            visibility TEXT NOT NULL DEFAULT 'deny' CHECK(visibility IN ('deny', 'allow')),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE(user_id, scope_type, scope_id, visibility)
        )");
        $this->ensureVisibilityRuleSchemaSupportsAllow();

        $this->backfillProviderVendors();
        $this->backfillProviderFrontendSortOrder();
        $this->backfillProviderEndpointPaths();

        $defaults = (int)$this->pdo->query("SELECT COUNT(*) FROM chat_ai_provider WHERE is_default = 1")->fetchColumn();
        if ($defaults === 0) {
            $this->pdo->exec("UPDATE chat_ai_provider SET is_default = 1 WHERE id = (SELECT id FROM chat_ai_provider ORDER BY sort_order, id LIMIT 1)");
        }
    }

    private function rebuildLegacySingleProviderTableIfNeeded(): void {
        $stmt = $this->pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'chat_ai_provider'");
        $sql = (string)($stmt->fetchColumn() ?: '');
        $stmt->closeCursor();
        if ($sql === '' || stripos(preg_replace('/\s+/', '', $sql), 'CHECK(id=1)') === false) {
            return;
        }

        $rows = $this->pdo->query("SELECT * FROM chat_ai_provider ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $startedTransaction = !$this->pdo->inTransaction();
        if ($startedTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec("CREATE TABLE chat_ai_provider_grouping_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                vendor_id INTEGER NOT NULL DEFAULT 0,
                name TEXT NOT NULL DEFAULT '聊天模型',
                provider_type TEXT NOT NULL DEFAULT 'openai_compatible',
                base_url TEXT NOT NULL DEFAULT '',
                endpoint_path TEXT NOT NULL DEFAULT '/v1/chat/completions',
                api_key TEXT NOT NULL DEFAULT '',
                model TEXT NOT NULL DEFAULT '',
                extra_params TEXT NOT NULL DEFAULT '{}',
                extra_headers TEXT NOT NULL DEFAULT '{}',
                reasoning_effort TEXT NOT NULL DEFAULT '',
                is_active INTEGER NOT NULL DEFAULT 1,
                is_default INTEGER NOT NULL DEFAULT 0,
                is_visible INTEGER NOT NULL DEFAULT 1,
                sort_order INTEGER NOT NULL DEFAULT 0,
                frontend_sort_order INTEGER NOT NULL DEFAULT 0,
                capabilities TEXT NOT NULL DEFAULT '{}',
                context_window INTEGER NOT NULL DEFAULT 0,
                max_output_tokens INTEGER NOT NULL DEFAULT 0,
                icon TEXT NOT NULL DEFAULT '',
                description TEXT NOT NULL DEFAULT '',
                updated_by INTEGER DEFAULT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )");
            $oldColumns = [];
            if (!empty($rows)) {
                $oldColumns = array_fill_keys(array_keys($rows[0]), true);
            }

            $insert = $this->pdo->prepare("INSERT INTO chat_ai_provider_grouping_new
                (id, vendor_id, name, provider_type, base_url, endpoint_path, api_key, model, extra_params, extra_headers, reasoning_effort, is_active, is_default, is_visible, sort_order, frontend_sort_order, capabilities, context_window, max_output_tokens, icon, description, updated_by, created_at, updated_at)
                VALUES (:id, :vendor_id, :name, :provider_type, :base_url, :endpoint_path, :api_key, :model, :extra_params, :extra_headers, :reasoning_effort, :is_active, :is_default, :is_visible, :sort_order, :frontend_sort_order, :capabilities, :context_window, :max_output_tokens, :icon, :description, :updated_by, :created_at, :updated_at)");
            $idx = 0;
            foreach ($rows as $row) {
                $rowId = (int)($row['id'] ?? 0);
                $params = [
                    ':vendor_id' => (int)($row['vendor_id'] ?? 0),
                    ':name' => (string)($row['name'] ?? '聊天模型'),
                    ':provider_type' => (string)($row['provider_type'] ?? 'openai_compatible'),
                    ':base_url' => ChatProviderEndpointResolver::stripKnownEndpoint((string)($row['base_url'] ?? '')),
                    ':endpoint_path' => !empty($oldColumns['endpoint_path'])
                        ? ChatProviderEndpointResolver::normalizeEndpointPath((string)($row['endpoint_path'] ?? ''))
                        : ChatProviderEndpointResolver::endpointFromLegacy((string)($row['base_url'] ?? ''), json_decode((string)($row['capabilities'] ?? '{}'), true) ?: []),
                    ':api_key' => (string)($row['api_key'] ?? ''),
                    ':model' => (string)($row['model'] ?? ''),
                    ':extra_params' => (string)($row['extra_params'] ?? '{}'),
                    ':extra_headers' => (string)($row['extra_headers'] ?? '{}'),
                    ':reasoning_effort' => (string)($row['reasoning_effort'] ?? ''),
                    ':is_active' => (int)($row['is_active'] ?? 1),
                    ':is_default' => (int)($row['is_default'] ?? ($idx === 0 ? 1 : 0)),
                    ':is_visible' => (int)($row['is_visible'] ?? 1),
                    ':sort_order' => (int)($row['sort_order'] ?? $idx),
                    ':frontend_sort_order' => (int)($row['frontend_sort_order'] ?? $idx),
                    ':capabilities' => (string)($row['capabilities'] ?? '{}'),
                    ':context_window' => (int)($row['context_window'] ?? 0),
                    ':max_output_tokens' => (int)($row['max_output_tokens'] ?? 0),
                    ':icon' => (string)($row['icon'] ?? ''),
                    ':description' => (string)($row['description'] ?? ''),
                    ':updated_by' => $row['updated_by'] ?? null,
                    ':created_at' => (string)($row['created_at'] ?? app_now()),
                    ':updated_at' => (string)($row['updated_at'] ?? app_now()),
                ];
                $params[':id'] = $rowId > 0 ? $rowId : null;
                $insert->execute($params);
                $idx++;
            }

            $this->pdo->exec('DROP TABLE chat_ai_provider');
            $this->pdo->exec('ALTER TABLE chat_ai_provider_grouping_new RENAME TO chat_ai_provider');
            if ($startedTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo->exec('DROP TABLE IF EXISTS chat_ai_provider_grouping_new');
            throw $e;
        }
    }

    private function backfillProviderVendors(): void {
        $rows = $this->pdo->query("SELECT * FROM chat_ai_provider WHERE vendor_id = 0 OR vendor_id IS NULL ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (empty($rows)) {
            return;
        }

        $vendorByKey = [];
        foreach ($this->pdo->query("SELECT id, base_url FROM chat_ai_vendor")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $vendor) {
            $vendorByKey[$this->providerVendorKey((string)($vendor['base_url'] ?? ''))] = (int)$vendor['id'];
        }

        $insertVendor = $this->pdo->prepare("INSERT INTO chat_ai_vendor
            (name, provider_type, base_url, api_key, is_active, is_visible, sort_order, updated_by, created_at, updated_at)
            VALUES (:name, :provider_type, :base_url, :api_key, :is_active, :is_visible, :sort_order, :updated_by, :created_at, :updated_at)");
        $updateProvider = $this->pdo->prepare("UPDATE chat_ai_provider SET vendor_id = :vendor_id WHERE id = :id");

        foreach ($rows as $row) {
            $baseUrl = ChatProviderEndpointResolver::stripKnownEndpoint($this->normalizeProviderBaseUrl((string)($row['base_url'] ?? '')));
            $key = $this->providerVendorKey($baseUrl);
            if ($key === '') {
                $key = '__provider_' . (int)($row['id'] ?? 0);
            }

            if (!isset($vendorByKey[$key])) {
                $now = app_now();
                $insertVendor->execute([
                    ':name' => $this->vendorNameFromUrl($baseUrl) ?: (string)($row['name'] ?? '默认厂商'),
                    ':provider_type' => (string)($row['provider_type'] ?? 'openai_compatible'),
                    ':base_url' => $baseUrl,
                    ':api_key' => (string)($row['api_key'] ?? ''),
                    ':is_active' => 1,
                    ':is_visible' => 1,
                    ':sort_order' => count($vendorByKey),
                    ':updated_by' => $row['updated_by'] ?? null,
                    ':created_at' => (string)($row['created_at'] ?? $now),
                    ':updated_at' => (string)($row['updated_at'] ?? $now),
                ]);
                $vendorByKey[$key] = (int)$this->pdo->lastInsertId();
            }

            $updateProvider->execute([
                ':vendor_id' => $vendorByKey[$key],
                ':id' => (int)$row['id'],
            ]);
        }
    }

    private function backfillProviderFrontendSortOrder(): void {
        if (!$this->columnExists('chat_ai_provider', 'frontend_sort_order')) {
            return;
        }
        $total = (int)$this->pdo->query("SELECT COUNT(*) FROM chat_ai_provider")->fetchColumn();
        $configured = (int)$this->pdo->query("SELECT COUNT(*) FROM chat_ai_provider WHERE frontend_sort_order <> 0")->fetchColumn();
        if ($total > 1 && $configured > 0) {
            return;
        }
        $rows = $this->pdo->query("
            SELECT p.id
            FROM chat_ai_provider p
            LEFT JOIN chat_ai_vendor v ON v.id = p.vendor_id
            ORDER BY COALESCE(v.sort_order, 999999), p.sort_order, p.id
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $update = $this->pdo->prepare("UPDATE chat_ai_provider SET frontend_sort_order = :sort_order WHERE id = :id");
        foreach ($rows as $idx => $row) {
            $update->execute([
                ':sort_order' => $idx,
                ':id' => (int)$row['id'],
            ]);
        }
    }

    private function backfillProviderEndpointPaths(): void {
        if (!$this->columnExists('chat_ai_provider', 'endpoint_path')) {
            return;
        }
        $rows = $this->pdo->query("SELECT p.id, p.base_url, p.endpoint_path, p.capabilities, v.base_url AS vendor_base_url
            FROM chat_ai_provider p
            LEFT JOIN chat_ai_vendor v ON v.id = p.vendor_id
            ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (empty($rows)) {
            return;
        }
        $update = $this->pdo->prepare("UPDATE chat_ai_provider SET endpoint_path = :endpoint_path, base_url = :base_url WHERE id = :id");
        foreach ($rows as $row) {
            $caps = json_decode((string)($row['capabilities'] ?? '{}'), true);
            $caps = is_array($caps) ? $caps : [];
            $currentEndpoint = trim((string)($row['endpoint_path'] ?? ''));
            $sourceUrl = (string)($row['base_url'] ?? '');
            if ($sourceUrl === '') {
                $sourceUrl = (string)($row['vendor_base_url'] ?? '');
            }
            $endpointPath = $currentEndpoint !== '' && $currentEndpoint !== ChatProviderEndpointResolver::DEFAULT_ENDPOINT
                ? ChatProviderEndpointResolver::normalizeEndpointPath($currentEndpoint)
                : ChatProviderEndpointResolver::endpointFromLegacy($sourceUrl, $caps);
            $baseUrl = ChatProviderEndpointResolver::stripKnownEndpoint($sourceUrl);
            $update->execute([
                ':id' => (int)$row['id'],
                ':endpoint_path' => $endpointPath,
                ':base_url' => $baseUrl,
            ]);
        }
    }

    private function ensureVisibilityRuleSchemaSupportsAllow(): void {
        $stmt = $this->pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'chat_user_model_visibility'");
        $sql = (string)($stmt ? $stmt->fetchColumn() : '');
        if ($stmt) {
            $stmt->closeCursor();
        }
        if ($sql !== '' && stripos($sql, "'allow'") !== false && stripos($sql, 'user_id, scope_type, scope_id, visibility') !== false) {
            return;
        }

        $rows = $this->pdo->query("SELECT id, user_id, scope_type, scope_id, visibility, created_at, updated_at FROM chat_user_model_visibility WHERE visibility IN ('deny', 'allow') ORDER BY id")
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $startedTransaction = !$this->pdo->inTransaction();
        if ($startedTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec('DROP TABLE IF EXISTS chat_user_model_visibility_new');
            $this->pdo->exec("CREATE TABLE chat_user_model_visibility_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                scope_type TEXT NOT NULL CHECK(scope_type IN ('vendor', 'model')),
                scope_id INTEGER NOT NULL,
                visibility TEXT NOT NULL DEFAULT 'deny' CHECK(visibility IN ('deny', 'allow')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE(user_id, scope_type, scope_id, visibility)
            )");

            $insert = $this->pdo->prepare("INSERT OR IGNORE INTO chat_user_model_visibility_new
                (id, user_id, scope_type, scope_id, visibility, created_at, updated_at)
                VALUES (:id, :user_id, :scope_type, :scope_id, :visibility, :created_at, :updated_at)");
            foreach ($rows as $row) {
                $insert->execute([
                    ':id' => (int)($row['id'] ?? 0),
                    ':user_id' => (int)($row['user_id'] ?? 0),
                    ':scope_type' => (string)($row['scope_type'] ?? 'model'),
                    ':scope_id' => (int)($row['scope_id'] ?? 0),
                    ':visibility' => (string)($row['visibility'] ?? 'deny'),
                    ':created_at' => (string)($row['created_at'] ?? app_now()),
                    ':updated_at' => (string)($row['updated_at'] ?? app_now()),
                ]);
            }

            $this->pdo->exec("DROP TABLE chat_user_model_visibility");
            $this->pdo->exec("ALTER TABLE chat_user_model_visibility_new RENAME TO chat_user_model_visibility");
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_user_model_visibility_user ON chat_user_model_visibility(user_id, scope_type, scope_id)');
            if ($startedTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo->exec('DROP TABLE IF EXISTS chat_user_model_visibility_new');
            throw $e;
        }
    }

    private function normalizeProviderBaseUrl(string $baseUrl): string {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === '') {
            return '';
        }
        return ChatProviderEndpointResolver::stripKnownEndpoint($baseUrl);
    }

    private function providerVendorKey(string $baseUrl): string {
        return strtolower($this->normalizeProviderBaseUrl($baseUrl));
    }

    private function vendorNameFromUrl(string $baseUrl): string {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            return $host;
        }
        return $baseUrl !== '' ? $baseUrl : '默认厂商';
    }

    private function columnExists(string $table, string $column): bool {
        $stmt = $this->pdo->query('PRAGMA table_info(' . $table . ')');
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            if ((string)$row['name'] === $column) {
                return true;
            }
        }
        return false;
    }
}
