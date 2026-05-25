<?php

class ChatAgentRunRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureTable();
    }

    public function create(int $conversationId, int $userId, int $assistantMessageId, string $generationRunId = '', string $skillName = 'auto', int $maxToolRounds = 1, int $maxToolCalls = 6, int $totalTimeoutSeconds = 90): array {
        $now = app_now();
        $runId = bin2hex(random_bytes(16));
        $stmt = $this->pdo->prepare("INSERT INTO chat_agent_runs
            (run_id, generation_run_id, conversation_id, assistant_message_id, user_id, skill_name, status, max_tool_rounds, max_tool_calls, total_timeout_seconds, tool_round_count, error_code, error_message, metadata, created_at, updated_at, finished_at)
            VALUES (:run_id, :generation_run_id, :conversation_id, :assistant_message_id, :user_id, :skill_name, 'running', :max_tool_rounds, :max_tool_calls, :total_timeout_seconds, 0, '', '', '{}', :created_at, :updated_at, NULL)");
        $stmt->execute([
            ':run_id' => $runId,
            ':generation_run_id' => $generationRunId,
            ':conversation_id' => $conversationId,
            ':assistant_message_id' => $assistantMessageId,
            ':user_id' => $userId,
            ':skill_name' => $skillName,
            ':max_tool_rounds' => max(1, $maxToolRounds),
            ':max_tool_calls' => max(1, $maxToolCalls),
            ':total_timeout_seconds' => max(1, $totalTimeoutSeconds),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return $this->find($runId, $userId) ?? [];
    }

    public function incrementToolRound(string $runId, int $userId): void {
        $stmt = $this->pdo->prepare('UPDATE chat_agent_runs SET tool_round_count = tool_round_count + 1, updated_at = :updated_at WHERE run_id = :run_id AND user_id = :user_id');
        $stmt->execute([':updated_at' => app_now(), ':run_id' => $runId, ':user_id' => $userId]);
    }

    public function markStatus(string $runId, int $userId, string $status, string $errorCode = '', string $errorMessage = ''): ?array {
        if (!in_array($status, ['running', 'waiting_tool', 'waiting_model', 'stopping', 'completed', 'failed', 'cancelled'], true)) {
            throw new InvalidArgumentException('无效的 agent run 状态');
        }
        $finishedAt = in_array($status, ['completed', 'failed', 'cancelled'], true) ? app_now() : null;
        $stmt = $this->pdo->prepare('UPDATE chat_agent_runs SET status = :status, error_code = :error_code, error_message = :error_message, updated_at = :updated_at, finished_at = :finished_at WHERE run_id = :run_id AND user_id = :user_id');
        $stmt->execute([
            ':status' => $status,
            ':error_code' => $errorCode,
            ':error_message' => $errorMessage,
            ':updated_at' => app_now(),
            ':finished_at' => $finishedAt,
            ':run_id' => $runId,
            ':user_id' => $userId,
        ]);
        return $this->find($runId, $userId);
    }

    public function find(string $runId, int $userId): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM chat_agent_runs WHERE run_id = :run_id AND user_id = :user_id LIMIT 1');
        $stmt->execute([':run_id' => $runId, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    private function ensureTable(): void {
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
        foreach ([
            'max_tool_calls' => 'ALTER TABLE chat_agent_runs ADD COLUMN max_tool_calls INTEGER NOT NULL DEFAULT 6',
            'total_timeout_seconds' => 'ALTER TABLE chat_agent_runs ADD COLUMN total_timeout_seconds INTEGER NOT NULL DEFAULT 90',
        ] as $column => $sql) {
            if (!$this->columnExists('chat_agent_runs', $column)) {
                $this->pdo->exec($sql);
            }
        }
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_agent_runs_conversation ON chat_agent_runs(conversation_id, user_id, status, updated_at)');
    }

    private function hydrate(array $row): array {
        $metadata = json_decode((string)($row['metadata'] ?? '{}'), true);
        $row['metadata'] = is_array($metadata) ? $metadata : [];
        foreach (['conversation_id', 'assistant_message_id', 'user_id', 'max_tool_rounds', 'max_tool_calls', 'total_timeout_seconds', 'tool_round_count'] as $key) {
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
