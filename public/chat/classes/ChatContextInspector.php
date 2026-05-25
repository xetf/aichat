<?php

require_once __DIR__ . '/ChatProviderEndpointResolver.php';

class ChatContextInspector {
    private PDO $chatPdo;
    private ChatConversationRepository $conversationRepo;
    private ChatMessageRepository $messageRepo;
    private ChatMemoryRepository $memoryRepo;
    private ChatGlobalPromptRepository $globalPromptRepo;
    private ChatSettingsRepository $settingsRepo;
    private ChatSummaryChunkRepository $summaryChunkRepo;

    public function __construct(PDO $chatPdo) {
        $this->chatPdo = $chatPdo;
        $this->conversationRepo = new ChatConversationRepository($chatPdo);
        $this->messageRepo = new ChatMessageRepository($chatPdo);
        $this->memoryRepo = new ChatMemoryRepository($chatPdo);
        $this->globalPromptRepo = new ChatGlobalPromptRepository($chatPdo);
        $this->settingsRepo = new ChatSettingsRepository($chatPdo);
        $this->summaryChunkRepo = new ChatSummaryChunkRepository($chatPdo);
    }

    public function listUsers(PDO $mainPdo, int $limit = 50): array {
        $limit = max(1, min(200, $limit));
        $stmt = $this->chatPdo->prepare("SELECT user_id, COUNT(*) AS conversations, MAX(updated_at) AS last_chat_at
            FROM chat_conversations
            WHERE deleted_at IS NULL
            GROUP BY user_id
            ORDER BY last_chat_at DESC
            LIMIT {$limit}");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ids = array_values(array_filter(array_map(static fn($row) => (int)($row['user_id'] ?? 0), $rows)));
        $users = $this->loadUsers($mainPdo, $ids);
        $out = [];
        foreach ($rows as $row) {
            $userId = (int)($row['user_id'] ?? 0);
            $user = $users[$userId] ?? [];
            $out[] = [
                'user_id' => $userId,
                'username' => (string)($user['username'] ?? ('用户 #' . $userId)),
                'display_name' => (string)($user['display_name'] ?? ''),
                'role' => (string)($user['role'] ?? ''),
                'status' => (string)($user['status'] ?? ''),
                'conversations' => (int)($row['conversations'] ?? 0),
                'last_chat_at' => (string)($row['last_chat_at'] ?? ''),
            ];
        }
        return $out;
    }

    public function listConversations(int $userId, int $limit = 100): array {
        $limit = max(1, min(200, $limit));
        $stmt = $this->chatPdo->prepare("SELECT id, user_id, title, summary, summary_message_id, summary_covered_start_at, summary_covered_end_at, summary_updated_at, memory_enabled, archived, pinned, created_at, updated_at
            FROM chat_conversations
            WHERE user_id = :user_id AND deleted_at IS NULL
            ORDER BY updated_at DESC, id DESC
            LIMIT {$limit}");
        $stmt->execute([':user_id' => $userId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $summary = trim((string)($row['summary'] ?? ''));
            $out[] = [
                'id' => (int)$row['id'],
                'user_id' => (int)$row['user_id'],
                'title' => (string)$row['title'],
                'has_summary' => $summary !== '',
                'summary_message_id' => (int)($row['summary_message_id'] ?? 0),
                'summary_covered_start_at' => (string)($row['summary_covered_start_at'] ?? ''),
                'summary_covered_end_at' => (string)($row['summary_covered_end_at'] ?? ''),
                'summary_updated_at' => (string)($row['summary_updated_at'] ?? ''),
                'memory_enabled' => !empty($row['memory_enabled']),
                'archived' => !empty($row['archived']),
                'pinned' => !empty($row['pinned']),
                'created_at' => (string)$row['created_at'],
                'updated_at' => (string)$row['updated_at'],
            ];
        }
        return $out;
    }

    public function listAssistantMessages(int $conversationId, int $userId, int $limit = 80): array {
        $limit = max(1, min(200, $limit));
        $stmt = $this->chatPdo->prepare("SELECT id, conversation_id, user_id, role, content, status, parent_user_message_id, sort_order, created_at, updated_at
            FROM chat_messages
            WHERE conversation_id = :conversation_id
              AND user_id = :user_id
              AND role = 'assistant'
              AND deleted_at IS NULL
            ORDER BY sort_order DESC, id DESC
            LIMIT {$limit}");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId]);
        $messages = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $preview = trim((string)($row['content'] ?? ''));
            $messages[] = [
                'id' => (int)$row['id'],
                'conversation_id' => (int)$row['conversation_id'],
                'user_id' => (int)$row['user_id'],
                'status' => (string)$row['status'],
                'parent_user_message_id' => (int)($row['parent_user_message_id'] ?? 0),
                'sort_order' => (float)($row['sort_order'] ?? 0),
                'preview' => self::previewText($preview, 120),
                'created_at' => (string)$row['created_at'],
                'updated_at' => (string)$row['updated_at'],
            ];
        }
        return $messages;
    }

    public function overview(): array {
        $settings = $this->settingsRepo->getAll(true);
        $embeddingProvider = null;
        $embeddingModel = '';
        $embeddingError = '';
        try {
            $embeddingProvider = $this->settingsRepo->getEmbeddingRuntimeProvider();
            if ($embeddingProvider !== null) {
                $embeddingModel = (new ChatEmbeddingClient($embeddingProvider))->getModel();
            }
        } catch (Throwable $e) {
            $embeddingError = $e->getMessage();
        }

        $recentErrors = $this->listRecentErrors(20);
        return [
            'generated_at' => app_now(),
            'settings' => [
                'summary_enabled' => !empty($settings['chat.summary_enabled']),
                'summary_trigger_messages' => (int)($settings['chat.summary_trigger_messages'] ?? 0),
                'summary_trigger_tokens' => (int)($settings['chat.summary_trigger_tokens'] ?? 0),
                'summary_chunk_context_limit' => (int)($settings['chat.summary_chunk_context_limit'] ?? 0),
                'memory_enabled' => !empty($settings['chat.memory_enabled']),
                'memory_limit' => (int)($settings['chat.memory_limit'] ?? 0),
                'auto_memory_enabled' => !empty($settings['chat.auto_memory_enabled']),
                'embedding_provider_configured' => $embeddingProvider !== null,
                'embedding_model' => $embeddingModel,
                'embedding_error' => $embeddingError,
            ],
            'summary' => $this->summaryOverview(),
            'memory' => $this->memoryOverview($embeddingModel),
            'generation' => $this->generationOverview(300),
            'errors' => [
                'log_exists' => !empty($recentErrors['exists']),
                'recent_count' => count($recentErrors['errors'] ?? []),
                'scanned_lines' => (int)($recentErrors['scanned_lines'] ?? 0),
                'log_path' => (string)($recentErrors['log_path'] ?? ''),
            ],
        ];
    }

    public function listRecentErrors(int $limit = 20): array {
        $limit = max(1, min(100, $limit));
        $logPath = AppConfig::path('LOG_PATH', APP_PRIVATE_ROOT . '/storage/logs/app.log');
        if (!is_file($logPath)) {
            return [
                'log_path' => $logPath,
                'exists' => false,
                'errors' => [],
            ];
        }

        $interestingCodes = [
            'CHAT_STREAM_FAILED' => true,
            'CHAT_CONTEXT_DEBUG_FAILED' => true,
            'CHAT_CONTEXT_OVERVIEW_QUERY_FAILED' => true,
            'CHAT_GLOBAL_PROMPT_CONTEXT_FAILED' => true,
            'CHAT_MEMORY_EMBED_RANK_FAILED' => true,
            'CHAT_MEMORY_SCHEMA_CHECK_FAILED' => true,
            'CHAT_MEMORY_SCHEMA_COLUMN_FAILED' => true,
            'CHAT_MEMORY_SCHEMA_INDEX_FAILED' => true,
            'CHAT_SUMMARY_FAILED' => true,
            'CHAT_AUTO_MEMORY_OUTER_FAILED' => true,
        ];
        $lines = $this->tailLogLines($logPath, 1200);
        $errors = [];
        for ($i = count($lines) - 1; $i >= 0 && count($errors) < $limit; $i--) {
            $line = trim((string)$lines[$i]);
            if ($line === '') {
                continue;
            }
            $entry = json_decode($line, true);
            if (!is_array($entry)) {
                continue;
            }
            $code = (string)($entry['code'] ?? '');
            $path = (string)($entry['path'] ?? '');
            if (!isset($interestingCodes[$code]) && strpos($code, 'CHAT_MEMORY_') !== 0) {
                continue;
            }
            $errors[] = [
                'level' => (string)($entry['level'] ?? ''),
                'time' => (string)($entry['time'] ?? ''),
                'path' => $path,
                'code' => $code,
                'message' => (string)($entry['message'] ?? ''),
                'context' => $this->compactLogContext(is_array($entry['context'] ?? null) ? $entry['context'] : []),
            ];
        }

        return [
            'log_path' => $logPath,
            'exists' => true,
            'scanned_lines' => count($lines),
            'errors' => $errors,
        ];
    }

    public function listStuckGenerationArtifacts(int $limit = 50, int $staleSeconds = 300): array {
        $limit = max(1, min(200, $limit));
        $staleSeconds = max(60, min(86400, $staleSeconds));
        $cutoff = date('Y-m-d H:i:s', time() - $staleSeconds);

        $runs = [];
        $runStmt = $this->chatPdo->prepare("SELECT run_id, conversation_id, assistant_message_id, user_id, status, metadata, created_at, updated_at
            FROM chat_generation_runs
            WHERE status IN ('running', 'stopping')
              AND updated_at < :cutoff
            ORDER BY updated_at ASC
            LIMIT {$limit}");
        $runStmt->execute([':cutoff' => $cutoff]);
        foreach ($runStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $metadata = json_decode((string)($row['metadata'] ?? '{}'), true);
            $runs[] = [
                'run_id' => (string)$row['run_id'],
                'conversation_id' => (int)$row['conversation_id'],
                'assistant_message_id' => (int)($row['assistant_message_id'] ?? 0),
                'user_id' => (int)$row['user_id'],
                'status' => (string)$row['status'],
                'metadata' => is_array($metadata) ? $metadata : [],
                'created_at' => (string)$row['created_at'],
                'updated_at' => (string)$row['updated_at'],
            ];
        }

        $messages = [];
        $messageStmt = $this->chatPdo->prepare("SELECT id, conversation_id, user_id, role, content, status, parent_user_message_id, created_at, updated_at
            FROM chat_messages
            WHERE role = 'assistant'
              AND deleted_at IS NULL
              AND (
                status = 'failed'
                OR (status = 'streaming' AND updated_at < :cutoff)
              )
            ORDER BY updated_at DESC, id DESC
            LIMIT {$limit}");
        $messageStmt->execute([':cutoff' => $cutoff]);
        foreach ($messageStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $messages[] = [
                'id' => (int)$row['id'],
                'conversation_id' => (int)$row['conversation_id'],
                'user_id' => (int)$row['user_id'],
                'role' => (string)$row['role'],
                'status' => (string)$row['status'],
                'parent_user_message_id' => (int)($row['parent_user_message_id'] ?? 0),
                'preview' => self::previewText((string)($row['content'] ?? ''), 160),
                'created_at' => (string)$row['created_at'],
                'updated_at' => (string)$row['updated_at'],
            ];
        }

        return [
            'cutoff' => $cutoff,
            'stale_seconds' => $staleSeconds,
            'runs' => $runs,
            'messages' => $messages,
        ];
    }

    public function listRecentAgentActivity(int $limit = 30): array {
        $limit = max(1, min(100, $limit));
        if (!$this->tableExists('chat_agent_runs') || !$this->tableExists('chat_tool_runs')) {
            return [
                'generated_at' => app_now(),
                'agents' => [],
                'tools' => [],
                'tables_ready' => false,
            ];
        }

        $agentStmt = $this->chatPdo->prepare("SELECT run_id, generation_run_id, conversation_id, assistant_message_id, user_id, skill_name, status, max_tool_calls, total_timeout_seconds, tool_round_count, error_code, error_message, created_at, updated_at, finished_at
            FROM chat_agent_runs
            ORDER BY updated_at DESC, rowid DESC
            LIMIT {$limit}");
        $agentStmt->execute();
        $agents = [];
        foreach ($agentStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $agents[] = [
                'run_id' => (string)($row['run_id'] ?? ''),
                'generation_run_id' => (string)($row['generation_run_id'] ?? ''),
                'conversation_id' => (int)($row['conversation_id'] ?? 0),
                'assistant_message_id' => (int)($row['assistant_message_id'] ?? 0),
                'user_id' => (int)($row['user_id'] ?? 0),
                'skill_name' => (string)($row['skill_name'] ?? ''),
                'status' => (string)($row['status'] ?? ''),
                'max_tool_calls' => (int)($row['max_tool_calls'] ?? 0),
                'total_timeout_seconds' => (int)($row['total_timeout_seconds'] ?? 0),
                'tool_round_count' => (int)($row['tool_round_count'] ?? 0),
                'error_code' => (string)($row['error_code'] ?? ''),
                'error_message' => self::previewText((string)($row['error_message'] ?? ''), 240),
                'created_at' => (string)($row['created_at'] ?? ''),
                'updated_at' => (string)($row['updated_at'] ?? ''),
                'finished_at' => (string)($row['finished_at'] ?? ''),
            ];
        }

        $toolStmt = $this->chatPdo->prepare("SELECT id, agent_run_id, conversation_id, assistant_message_id, user_id, tool_name, executor_type, status, result_summary, error_code, error_message, attempt_count, duration_ms, context_chars, created_at, updated_at, finished_at
            FROM chat_tool_runs
            ORDER BY id DESC
            LIMIT {$limit}");
        $toolStmt->execute();
        $tools = [];
        foreach ($toolStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $summary = trim((string)($row['result_summary'] ?? ''));
            if ($summary === '') {
                $summary = trim((string)($row['error_message'] ?? ''));
            }
            $tools[] = [
                'id' => (int)($row['id'] ?? 0),
                'agent_run_id' => (string)($row['agent_run_id'] ?? ''),
                'conversation_id' => (int)($row['conversation_id'] ?? 0),
                'assistant_message_id' => (int)($row['assistant_message_id'] ?? 0),
                'user_id' => (int)($row['user_id'] ?? 0),
                'tool_name' => (string)($row['tool_name'] ?? ''),
                'executor_type' => (string)($row['executor_type'] ?? ''),
                'status' => (string)($row['status'] ?? ''),
                'summary' => self::previewText($summary, 260),
                'error_code' => (string)($row['error_code'] ?? ''),
                'attempt_count' => (int)($row['attempt_count'] ?? 0),
                'duration_ms' => (int)($row['duration_ms'] ?? 0),
                'context_chars' => (int)($row['context_chars'] ?? 0),
                'created_at' => (string)($row['created_at'] ?? ''),
                'updated_at' => (string)($row['updated_at'] ?? ''),
                'finished_at' => (string)($row['finished_at'] ?? ''),
            ];
        }

        return [
            'generated_at' => app_now(),
            'agents' => $agents,
            'tools' => $tools,
            'tables_ready' => true,
        ];
    }

    public function repairStuckGenerationArtifacts(int $staleSeconds = 300): array {
        $staleSeconds = max(60, min(86400, $staleSeconds));
        $cutoff = date('Y-m-d H:i:s', time() - $staleSeconds);
        $now = app_now();

        $runStmt = $this->chatPdo->prepare("UPDATE chat_generation_runs
            SET status = 'stopped', updated_at = :now
            WHERE status IN ('running', 'stopping')
              AND updated_at < :cutoff");
        $runStmt->execute([':now' => $now, ':cutoff' => $cutoff]);

        $messageSelect = $this->chatPdo->prepare("SELECT id, metadata
            FROM chat_messages
            WHERE role = 'assistant'
              AND deleted_at IS NULL
              AND status = 'streaming'
              AND updated_at < :cutoff");
        $messageSelect->execute([':cutoff' => $cutoff]);
        $staleMessages = $messageSelect->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $messageUpdate = $this->chatPdo->prepare("UPDATE chat_messages
            SET status = 'cancelled',
                metadata = :metadata,
                updated_at = :now
            WHERE id = :id
              AND role = 'assistant'
              AND deleted_at IS NULL
              AND status = 'streaming'");
        $messagesCancelled = 0;
        foreach ($staleMessages as $row) {
            $metadata = json_decode((string)($row['metadata'] ?? '{}'), true);
            if (!is_array($metadata)) {
                $metadata = [];
            }
            $metadata['repair_reason'] = 'stale_streaming_cancelled';
            $messageUpdate->execute([
                ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                ':now' => $now,
                ':id' => (int)$row['id'],
            ]);
            $messagesCancelled += $messageUpdate->rowCount();
        }

        return [
            'cutoff' => $cutoff,
            'stale_seconds' => $staleSeconds,
            'runs_stopped' => $runStmt->rowCount(),
            'messages_cancelled' => $messagesCancelled,
        ];
    }

    private function summaryOverview(): array {
        $conversation = $this->fetchOne("SELECT
                COUNT(*) AS total_conversations,
                SUM(CASE WHEN summary <> '' THEN 1 ELSE 0 END) AS with_summary,
                SUM(CASE WHEN summary <> '' AND (summary_covered_start_at IS NULL OR summary_covered_start_at = '' OR summary_covered_end_at IS NULL OR summary_covered_end_at = '') THEN 1 ELSE 0 END) AS missing_time_range,
                MAX(summary_updated_at) AS last_summary_at
            FROM chat_conversations
            WHERE deleted_at IS NULL");
        $chunks = $this->tableExists('chat_summary_chunks')
            ? $this->fetchOne("SELECT
                    COUNT(*) AS chunk_count,
                    SUM(CASE WHEN covered_start_at IS NULL OR covered_start_at = '' OR covered_end_at IS NULL OR covered_end_at = '' THEN 1 ELSE 0 END) AS chunks_missing_time_range,
                    MAX(created_at) AS last_chunk_at
                FROM chat_summary_chunks")
            : [];

        return [
            'total_conversations' => (int)($conversation['total_conversations'] ?? 0),
            'with_summary' => (int)($conversation['with_summary'] ?? 0),
            'missing_time_range' => (int)($conversation['missing_time_range'] ?? 0),
            'last_summary_at' => (string)($conversation['last_summary_at'] ?? ''),
            'chunk_count' => (int)($chunks['chunk_count'] ?? 0),
            'chunks_missing_time_range' => (int)($chunks['chunks_missing_time_range'] ?? 0),
            'last_chunk_at' => (string)($chunks['last_chunk_at'] ?? ''),
        ];
    }

    private function memoryOverview(string $embeddingModel = ''): array {
        $now = app_now();
        $minConfidence = ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE;
        $eligibleSql = ChatMemoryGovernance::contextEligibilitySql(':now', ':min_confidence');
        $memory = $this->fetchOne("SELECT
                COUNT(*) AS total_memories,
                SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) AS enabled_memories,
                SUM(CASE WHEN {$eligibleSql} THEN 1 ELSE 0 END) AS injectable_memories,
                SUM(CASE WHEN memory_type = 'temporary_state' THEN 1 ELSE 0 END) AS temporary_memories,
                SUM(CASE WHEN governance_status <> 'provisional' AND superseded_by_id <> 0 THEN 1 ELSE 0 END) AS superseded_memories,
                SUM(CASE WHEN confidence < :min_confidence THEN 1 ELSE 0 END) AS low_confidence_memories,
                SUM(CASE WHEN expires_at IS NOT NULL AND expires_at <> '' AND expires_at <= :now THEN 1 ELSE 0 END) AS expired_memories,
                SUM(CASE WHEN governance_status = 'provisional' THEN 1 ELSE 0 END) AS provisional_memories,
                SUM(CASE WHEN subject_key <> '' THEN 1 ELSE 0 END) AS governed_memories,
                MAX(updated_at) AS last_memory_at
            FROM chat_memories
            WHERE deleted_at IS NULL", [
            ':min_confidence' => $minConfidence,
            ':now' => $now,
        ]);

        $missingEmbedding = null;
        if ($embeddingModel !== '') {
            $row = $this->fetchOne("SELECT COUNT(*) AS missing_embedding
                FROM chat_memories
                WHERE deleted_at IS NULL
                  AND ({$eligibleSql})
                  AND (embedding IS NULL OR embedding_model != :model OR embedding_model = '')", [
                ':min_confidence' => $minConfidence,
                ':now' => $now,
                ':model' => $embeddingModel,
            ]);
            $missingEmbedding = (int)($row['missing_embedding'] ?? 0);
        }

        return [
            'total_memories' => (int)($memory['total_memories'] ?? 0),
            'enabled_memories' => (int)($memory['enabled_memories'] ?? 0),
            'injectable_memories' => (int)($memory['injectable_memories'] ?? 0),
            'temporary_memories' => (int)($memory['temporary_memories'] ?? 0),
            'superseded_memories' => (int)($memory['superseded_memories'] ?? 0),
            'low_confidence_memories' => (int)($memory['low_confidence_memories'] ?? 0),
            'expired_memories' => (int)($memory['expired_memories'] ?? 0),
            'provisional_memories' => (int)($memory['provisional_memories'] ?? 0),
            'governed_memories' => (int)($memory['governed_memories'] ?? 0),
            'missing_embedding' => $missingEmbedding,
            'last_memory_at' => (string)($memory['last_memory_at'] ?? ''),
        ];
    }

    private function generationOverview(int $staleSeconds): array {
        $staleSeconds = max(60, min(86400, $staleSeconds));
        $cutoff = date('Y-m-d H:i:s', time() - $staleSeconds);
        $runs = $this->fetchOne("SELECT
                SUM(CASE WHEN status IN ('running', 'stopping') THEN 1 ELSE 0 END) AS active_runs,
                SUM(CASE WHEN status IN ('running', 'stopping') AND updated_at < :cutoff THEN 1 ELSE 0 END) AS stale_runs
            FROM chat_generation_runs", [':cutoff' => $cutoff]);
        $messages = $this->fetchOne("SELECT
                SUM(CASE WHEN role = 'assistant' AND status = 'streaming' AND deleted_at IS NULL THEN 1 ELSE 0 END) AS streaming_messages,
                SUM(CASE WHEN role = 'assistant' AND status = 'streaming' AND deleted_at IS NULL AND updated_at < :cutoff THEN 1 ELSE 0 END) AS stale_streaming_messages,
                SUM(CASE WHEN role = 'assistant' AND status = 'failed' AND deleted_at IS NULL THEN 1 ELSE 0 END) AS failed_messages
            FROM chat_messages", [':cutoff' => $cutoff]);

        return [
            'cutoff' => $cutoff,
            'stale_seconds' => $staleSeconds,
            'active_runs' => (int)($runs['active_runs'] ?? 0),
            'stale_runs' => (int)($runs['stale_runs'] ?? 0),
            'streaming_messages' => (int)($messages['streaming_messages'] ?? 0),
            'stale_streaming_messages' => (int)($messages['stale_streaming_messages'] ?? 0),
            'failed_messages' => (int)($messages['failed_messages'] ?? 0),
        ];
    }

    public function preview(int $conversationId, int $userId, int $assistantMessageId, array $options = []): array {
        $conversation = $this->conversationRepo->findForUser($conversationId, $userId);
        if ($conversation === null) {
            throw new InvalidArgumentException('会话不存在或已删除');
        }
        $assistant = $this->messageRepo->find($assistantMessageId, $userId);
        if ($assistant === null || (int)$assistant['conversation_id'] !== $conversationId || (string)$assistant['role'] !== 'assistant') {
            throw new InvalidArgumentException('助手消息不存在或不属于该会话');
        }
        $userMessage = $this->resolveParentUserMessage($conversationId, $userId, $assistant);
        if ($userMessage === null) {
            throw new InvalidArgumentException('未找到这条助手回复对应的用户消息');
        }

        $provider = $this->resolveProvider($assistant, $options);
        $providerCaps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
        $settings = $this->settingsRepo->getAll(true);
        $contextLimit = max(1, min(50, (int)($settings['chat.recent_context_limit'] ?? 20)));
        $requestNow = trim((string)($options['request_now'] ?? ''));
        if ($requestNow === '') {
            $requestNow = (string)($assistant['created_at'] ?? app_now());
        }
        $mode = trim((string)($options['mode'] ?? 'historical'));
        if (!in_array($mode, ['historical', 'current'], true)) {
            $mode = 'historical';
        }

        $memoryV2Store = null;
        if (!empty($settings['chat.memory_v2_enabled'])) {
            try {
                $memoryV2Store = new ChatMemoryV2Store(ChatMemoryV2Database::getInstance()->getPDO());
            } catch (Throwable $e) {
                AppLogger::warning('CHAT_CONTEXT_INSPECTOR_MEMORY_V2_UNAVAILABLE', ['message' => $e->getMessage(), 'user_id' => $userId]);
            }
        }
        $builder = new ChatContextBuilder(
            $this->messageRepo,
            $this->memoryRepo,
            $this->globalPromptRepo,
            $this->settingsRepo,
            $this->summaryChunkRepo,
            $memoryV2Store
        );
        $contextBuild = $builder->build([
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'conversation' => $conversation,
            'provider' => $provider,
            'provider_caps' => $providerCaps,
            'settings' => $settings,
            'chat_completion_image_mode' => false,
            'request_now' => $requestNow,
            'content' => (string)$userMessage['content'],
            'mode' => 'regenerate',
            'user_message' => $userMessage,
            'assistant_message' => $assistant,
            'resolved_references' => [],
            'sanitized_attachments' => [],
            'context_limit' => $contextLimit,
            'disable_embedding_retrieval' => true,
        ]);

        $preMergeMessages = $contextBuild['messages'];
        $systemBeforeMerge = $this->countRoleMessages($preMergeMessages, 'system');
        $mergedMessages = $this->mergeSystemMessages($preMergeMessages);
        $systemAfterMerge = $this->countRoleMessages($mergedMessages, 'system');
        $flattenedMessages = $this->maybeFlattenReasoningContext($mergedMessages, $provider, false);

        $run = $this->findRunForAssistant($assistantMessageId, $userId);
        $historicalRequest = is_array($assistant['metadata']['request'] ?? null) ? $assistant['metadata']['request'] : [];
        $historicalContextBuild = is_array($historicalRequest['context_build'] ?? null) ? $historicalRequest['context_build'] : [];

        return [
            'conversation' => $this->compactConversation($conversation),
            'user_message' => $this->compactMessage($userMessage),
            'assistant_message' => $this->compactMessage($assistant),
            'provider' => $this->compactProvider($provider),
            'request_time' => $requestNow,
            'mode' => $mode,
            'notes' => [
                'preview_is_rebuilt' => true,
                'tools_not_executed' => true,
                'attachments_not_replayed' => true,
                'embedding_retrieval_disabled' => true,
                'historical_mode_hint' => '重建预览使用当前摘要/记忆/设置，适合诊断结构；历史 run 元数据用于对照当时真实记录。',
            ],
            'messages' => [
                'pre_merge' => $this->formatMessages($preMergeMessages),
                'after_system_merge' => $this->formatMessages($mergedMessages),
                'final' => $this->formatMessages($flattenedMessages),
            ],
            'diagnostics' => [
                'rebuilt' => array_merge($contextBuild['diagnostics'] ?? [], [
                    'context_message_count_pre_merge' => count($preMergeMessages),
                    'context_message_count_after_merge' => count($mergedMessages),
                    'context_message_count_final' => count($flattenedMessages),
                    'system_messages_before_merge' => $systemBeforeMerge,
                    'system_messages_after_merge' => $systemAfterMerge,
                    'system_messages_merged' => $systemBeforeMerge > $systemAfterMerge,
                    'prompt_tokens_estimate_final' => ChatTokenizer::estimateMessages($flattenedMessages),
                ]),
                'historical_run' => [
                    'run' => $run,
                    'assistant_request' => $historicalRequest,
                    'context_build' => $historicalContextBuild,
                ],
            ],
        ];
    }

    private function resolveParentUserMessage(int $conversationId, int $userId, array $assistant): ?array {
        $parentId = (int)($assistant['parent_user_message_id'] ?? 0);
        if ($parentId > 0) {
            $parent = $this->messageRepo->find($parentId, $userId);
            if ($parent !== null && (int)$parent['conversation_id'] === $conversationId && (string)$parent['role'] === 'user') {
                return $parent;
            }
        }
        return $this->messageRepo->findPreviousUserMessage($conversationId, $userId, (int)$assistant['id']);
    }

    private function resolveProvider(array $assistant, array $options): array {
        $providerId = isset($options['provider_id']) ? (int)$options['provider_id'] : 0;
        if ($providerId > 0) {
            $provider = $this->settingsRepo->getProvider(true, $providerId);
            if ($provider !== null) {
                return $provider;
            }
        }
        $metadataProviderId = (int)($assistant['metadata']['provider']['provider_id'] ?? $assistant['metadata']['request']['provider_id'] ?? 0);
        if ($metadataProviderId > 0) {
            $provider = $this->settingsRepo->getProvider(true, $metadataProviderId);
            if ($provider !== null) {
                return $provider;
            }
        }
        return $this->settingsRepo->getRuntimeProvider() ?: [
            'id' => 0,
            'name' => '未知提供商',
            'provider_type' => '',
            'model' => '',
            'context_window' => 0,
            'capabilities' => ChatModelPresets::baseDefaults(),
        ];
    }

    private function findRunForAssistant(int $assistantMessageId, int $userId): ?array {
        $stmt = $this->chatPdo->prepare("SELECT run_id, conversation_id, assistant_message_id, user_id, status, metadata, created_at, updated_at
            FROM chat_generation_runs
            WHERE assistant_message_id = :assistant_message_id AND user_id = :user_id
            ORDER BY updated_at DESC
            LIMIT 1");
        $stmt->execute([':assistant_message_id' => $assistantMessageId, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $metadata = json_decode((string)($row['metadata'] ?? '{}'), true);
        return [
            'run_id' => (string)$row['run_id'],
            'conversation_id' => (int)$row['conversation_id'],
            'assistant_message_id' => (int)$row['assistant_message_id'],
            'user_id' => (int)$row['user_id'],
            'status' => (string)$row['status'],
            'metadata' => is_array($metadata) ? $metadata : [],
            'created_at' => (string)$row['created_at'],
            'updated_at' => (string)$row['updated_at'],
        ];
    }

    private function loadUsers(PDO $mainPdo, array $ids): array {
        $ids = array_values(array_unique(array_filter($ids, static fn($id) => $id > 0)));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $mainPdo->prepare("SELECT id, username, display_name, role, status FROM users WHERE id IN ({$placeholders})");
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int)$row['id']] = $row;
        }
        return $out;
    }

    private function fetchOne(string $sql, array $params = []): array {
        try {
            $stmt = $this->chatPdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : [];
        } catch (Throwable $e) {
            AppLogger::warning('CHAT_CONTEXT_OVERVIEW_QUERY_FAILED', ['message' => $e->getMessage()]);
            return [];
        }
    }

    private function tableExists(string $table): bool {
        try {
            $stmt = $this->chatPdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = :name LIMIT 1");
            $stmt->execute([':name' => $table]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    private function tailLogLines(string $path, int $maxLines): array {
        $maxLines = max(1, min(5000, $maxLines));
        $maxBytes = 1024 * 1024 * 2;
        $size = filesize($path);
        if ($size === false || $size <= $maxBytes) {
            $lines = @file($path, FILE_IGNORE_NEW_LINES);
            return is_array($lines) ? array_slice($lines, -$maxLines) : [];
        }

        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }
        try {
            fseek($fh, -$maxBytes, SEEK_END);
            $data = stream_get_contents($fh);
            if (!is_string($data)) {
                return [];
            }
            $lines = preg_split('/\R/u', $data) ?: [];
            return array_slice($lines, -$maxLines);
        } finally {
            fclose($fh);
        }
    }

    private function compactLogContext(array $context): array {
        $redacted = [];
        foreach ($context as $key => $value) {
            $keyString = (string)$key;
            $redacted[$keyString] = $this->compactLogValue($keyString, $value);
        }
        return $redacted;
    }

    private function compactLogValue(string $key, $value, int $depth = 0) {
        if (preg_match('/(api[_-]?key|token|secret|password)/i', $key)) {
            return '[redacted]';
        }
        if (is_array($value)) {
            if ($depth >= 4) {
                return '[array]';
            }
            $out = [];
            $count = 0;
            foreach ($value as $childKey => $childValue) {
                if ($count >= 40) {
                    $out['...'] = 'truncated';
                    break;
                }
                $childKeyString = (string)$childKey;
                $out[$childKeyString] = $this->compactLogValue($childKeyString, $childValue, $depth + 1);
                $count++;
            }
            return $out;
        }
        if (is_scalar($value) || $value === null) {
            return is_string($value) ? $this->truncateString($value, 1200) : $value;
        }
        return '[' . gettype($value) . ']';
    }

    private function truncateString(string $value, int $maxChars): string {
        $maxChars = max(1, $maxChars);
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        if ($length <= $maxChars) {
            return $value;
        }
        $slice = function_exists('mb_substr') ? mb_substr($value, 0, $maxChars, 'UTF-8') : substr($value, 0, $maxChars);
        return $slice . '...';
    }

    private static function previewText(string $text, int $maxChars): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return '';
        }
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length <= $maxChars) {
            return $text;
        }
        return (function_exists('mb_substr') ? mb_substr($text, 0, $maxChars, 'UTF-8') : substr($text, 0, $maxChars * 3)) . '...';
    }

    private function compactConversation(array $conversation): array {
        return [
            'id' => (int)($conversation['id'] ?? 0),
            'user_id' => (int)($conversation['user_id'] ?? 0),
            'title' => (string)($conversation['title'] ?? ''),
            'has_summary' => trim((string)($conversation['summary'] ?? '')) !== '',
            'summary_message_id' => (int)($conversation['summary_message_id'] ?? 0),
            'summary_covered_start_at' => (string)($conversation['summary_covered_start_at'] ?? ''),
            'summary_covered_end_at' => (string)($conversation['summary_covered_end_at'] ?? ''),
            'summary_updated_at' => (string)($conversation['summary_updated_at'] ?? ''),
            'memory_enabled' => !empty($conversation['memory_enabled']),
            'created_at' => (string)($conversation['created_at'] ?? ''),
            'updated_at' => (string)($conversation['updated_at'] ?? ''),
        ];
    }

    private function compactMessage(array $message): array {
        return [
            'id' => (int)($message['id'] ?? 0),
            'conversation_id' => (int)($message['conversation_id'] ?? 0),
            'user_id' => (int)($message['user_id'] ?? 0),
            'role' => (string)($message['role'] ?? ''),
            'status' => (string)($message['status'] ?? ''),
            'parent_user_message_id' => (int)($message['parent_user_message_id'] ?? 0),
            'content' => (string)($message['content'] ?? ''),
            'created_at' => (string)($message['created_at'] ?? ''),
            'updated_at' => (string)($message['updated_at'] ?? ''),
        ];
    }

    private function compactProvider(array $provider): array {
        return [
            'id' => (int)($provider['id'] ?? 0),
            'name' => (string)($provider['name'] ?? ''),
            'provider_type' => (string)($provider['provider_type'] ?? ''),
            'model' => (string)($provider['model'] ?? ''),
            'context_window' => (int)($provider['context_window'] ?? 0),
            'capabilities' => is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [],
        ];
    }

    private function formatMessages(array $messages): array {
        $out = [];
        foreach ($messages as $index => $message) {
            $content = $message['content'] ?? '';
            $text = $this->messageContentToText($content);
            $out[] = [
                'index' => $index + 1,
                'role' => (string)($message['role'] ?? ''),
                'content' => $content,
                'text' => $text,
                'preview' => self::previewText($text, 180),
                'tokens' => ChatTokenizer::estimateMessages([$message]),
                'content_type' => is_array($content) ? 'multimodal' : 'text',
            ];
        }
        return $out;
    }

    private function messageContentToText($content): string {
        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'text') {
                    $parts[] = (string)($part['text'] ?? '');
                } elseif (is_array($part) && ($part['type'] ?? '') === 'image_url') {
                    $parts[] = '[图片输入]';
                }
            }
            return trim(implode("\n\n", $parts));
        }
        return (string)$content;
    }

    private function countRoleMessages(array $messages, string $role): int {
        $count = 0;
        foreach ($messages as $message) {
            if (is_array($message) && (string)($message['role'] ?? '') === $role) {
                $count++;
            }
        }
        return $count;
    }

    private function mergeSystemMessages(array $messages): array {
        $systemBlocks = [];
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            if ((string)($message['role'] ?? '') === 'system') {
                $content = trim((string)($message['content'] ?? ''));
                if ($content !== '') {
                    $systemBlocks[] = $content;
                }
            }
        }
        if (empty($systemBlocks)) {
            return $messages;
        }
        $merged = [];
        $inserted = false;
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            if ((string)($message['role'] ?? '') === 'system') {
                continue;
            }
            if (!$inserted) {
                $merged[] = ['role' => 'system', 'content' => implode("\n\n", $systemBlocks)];
                $inserted = true;
            }
            $merged[] = $message;
        }
        if (!$inserted) {
            $merged[] = ['role' => 'system', 'content' => implode("\n\n", $systemBlocks)];
        }
        return $merged;
    }

    private function maybeFlattenReasoningContext(array $messages, array $provider, bool $reasoningEnabled): array {
        if (!$reasoningEnabled || !$this->shouldFlattenReasoningContext($provider)) {
            return $messages;
        }
        $lastUserIndex = -1;
        $hasAssistantHistory = false;
        foreach ($messages as $index => $message) {
            $role = (string)($message['role'] ?? '');
            if ($role === 'user') {
                $lastUserIndex = $index;
            } elseif ($role === 'assistant') {
                $hasAssistantHistory = true;
            }
        }
        if ($lastUserIndex < 0 || !$hasAssistantHistory) {
            return $messages;
        }

        $systemBlocks = [];
        $historyLines = [];
        foreach ($messages as $index => $message) {
            if (!is_array($message) || $index === $lastUserIndex) {
                continue;
            }
            $role = (string)($message['role'] ?? '');
            $content = trim($this->messageContentToText($message['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            if ($role === 'system') {
                $systemBlocks[] = $content;
            } elseif (in_array($role, ['user', 'assistant'], true)) {
                $historyLines[] = ($role === 'assistant' ? '助手' : '用户') . "：\n" . $content;
            }
        }
        if (!empty($historyLines)) {
            $systemBlocks[] = "以下是本会话此前内容，仅用于保持上下文连续：\n\n" . implode("\n\n", $historyLines);
        }
        $flattened = [];
        if (!empty($systemBlocks)) {
            $flattened[] = ['role' => 'system', 'content' => implode("\n\n", $systemBlocks)];
        }
        $flattened[] = $messages[$lastUserIndex];
        return $flattened;
    }

    private function shouldFlattenReasoningContext(array $provider): bool {
        $mode = strtolower(trim(AppConfig::get('CHAT_AI_REASONING_CONTEXT_MODE', 'auto')));
        if (in_array($mode, ['off', 'disabled', 'none', 'normal'], true)) {
            return false;
        }
        if (in_array($mode, ['flatten', 'on', 'enabled'], true)) {
            return true;
        }
        $model = strtolower((string)($provider['model'] ?? ''));
        $providerType = strtolower((string)($provider['provider_type'] ?? ''));
        $basePath = strtolower((string)(parse_url(ChatProviderEndpointResolver::resolveUrl($provider), PHP_URL_PATH) ?: ''));
        if (preg_match('#/responses/?$#', $basePath) === 1) {
            return false;
        }
        $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
        $compatMode = strtolower(trim((string)($caps['reasoning_context_mode'] ?? $caps['features']['reasoning_context_mode'] ?? '')));
        if (in_array($compatMode, ['flatten', 'on', 'enabled'], true)) {
            return true;
        }
        if (in_array($compatMode, ['off', 'disabled', 'none', 'normal'], true)) {
            return false;
        }
        return (preg_match('/(^|[\/:_-])gpt-5(\.|-|_|$)/', $model) || strpos($model, 'gpt-5.5') !== false)
            && (strpos($providerType, 'openai') !== false || $providerType === '');
    }
}
