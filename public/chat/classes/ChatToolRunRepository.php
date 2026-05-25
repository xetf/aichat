<?php

class ChatToolRunRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureTable();
    }

    public function start(string $agentRunId, int $conversationId, int $assistantMessageId, int $userId, string $toolName, string $executorType, array $arguments = []): array {
        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT INTO chat_tool_runs
            (agent_run_id, conversation_id, assistant_message_id, user_id, tool_name, executor_type, status, arguments_json, result_json, result_summary, file_id, context_injected, context_chars, error_code, error_message, attempt_count, metadata, started_at, finished_at, duration_ms, created_at, updated_at)
            VALUES (:agent_run_id, :conversation_id, :assistant_message_id, :user_id, :tool_name, :executor_type, 'running', :arguments_json, '{}', '', 0, 0, 0, '', '', 1, '{}', :started_at, NULL, 0, :created_at, :updated_at)");
        $stmt->execute([
            ':agent_run_id' => $agentRunId,
            ':conversation_id' => $conversationId,
            ':assistant_message_id' => $assistantMessageId,
            ':user_id' => $userId,
            ':tool_name' => $toolName,
            ':executor_type' => $executorType,
            ':arguments_json' => json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':started_at' => $now,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return $this->find((int)$this->pdo->lastInsertId(), $userId) ?? [];
    }

    public function complete(int $id, int $userId, array $result, int $durationMs, string $resultSummary = '', int $fileId = 0, bool $contextInjected = false, int $contextChars = 0, int $attemptCount = 1): ?array {
        $now = app_now();
        $stmt = $this->pdo->prepare("UPDATE chat_tool_runs SET status = 'completed', result_json = :result_json, result_summary = :result_summary, file_id = :file_id, context_injected = :context_injected, context_chars = :context_chars, attempt_count = :attempt_count, finished_at = :finished_at, duration_ms = :duration_ms, updated_at = :updated_at WHERE id = :id AND user_id = :user_id");
        $stmt->execute([
            ':result_json' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ':result_summary' => $resultSummary,
            ':file_id' => max(0, $fileId),
            ':context_injected' => $contextInjected ? 1 : 0,
            ':context_chars' => max(0, $contextChars),
            ':attempt_count' => max(1, $attemptCount),
            ':finished_at' => $now,
            ':duration_ms' => max(0, $durationMs),
            ':updated_at' => $now,
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $this->find($id, $userId);
    }

    public function fail(int $id, int $userId, string $errorCode, string $errorMessage, int $durationMs, string $resultSummary = '', int $attemptCount = 1): ?array {
        $now = app_now();
        $stmt = $this->pdo->prepare("UPDATE chat_tool_runs SET status = 'failed', result_summary = :result_summary, error_code = :error_code, error_message = :error_message, attempt_count = :attempt_count, finished_at = :finished_at, duration_ms = :duration_ms, updated_at = :updated_at WHERE id = :id AND user_id = :user_id");
        $stmt->execute([
            ':result_summary' => $resultSummary,
            ':error_code' => $errorCode,
            ':error_message' => $errorMessage,
            ':attempt_count' => max(1, $attemptCount),
            ':finished_at' => $now,
            ':duration_ms' => max(0, $durationMs),
            ':updated_at' => $now,
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $this->find($id, $userId);
    }

    public function listByMessage(int $assistantMessageId, int $userId): array {
        $stmt = $this->pdo->prepare('SELECT * FROM chat_tool_runs WHERE assistant_message_id = :assistant_message_id AND user_id = :user_id ORDER BY id ASC');
        $stmt->execute([':assistant_message_id' => $assistantMessageId, ':user_id' => $userId]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function find(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM chat_tool_runs WHERE id = :id AND user_id = :user_id LIMIT 1');
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    private function ensureTable(): void {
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
        foreach ([
            'result_summary' => 'ALTER TABLE chat_tool_runs ADD COLUMN result_summary TEXT NOT NULL DEFAULT \'\'',
            'file_id' => 'ALTER TABLE chat_tool_runs ADD COLUMN file_id INTEGER NOT NULL DEFAULT 0',
            'context_injected' => 'ALTER TABLE chat_tool_runs ADD COLUMN context_injected INTEGER NOT NULL DEFAULT 0',
            'context_chars' => 'ALTER TABLE chat_tool_runs ADD COLUMN context_chars INTEGER NOT NULL DEFAULT 0',
        ] as $column => $sql) {
            if (!$this->columnExists('chat_tool_runs', $column)) {
                $this->pdo->exec($sql);
            }
        }
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tool_runs_agent ON chat_tool_runs(agent_run_id, status, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_tool_runs_message ON chat_tool_runs(assistant_message_id, user_id, updated_at)');
    }

    private function hydrate(array $row): array {
        foreach (['arguments_json', 'result_json', 'metadata'] as $key) {
            $decoded = json_decode((string)($row[$key] ?? '{}'), true);
            $row[$key] = is_array($decoded) ? $decoded : [];
        }
        foreach (['id', 'conversation_id', 'assistant_message_id', 'user_id', 'attempt_count', 'duration_ms', 'file_id', 'context_injected', 'context_chars'] as $key) {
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
