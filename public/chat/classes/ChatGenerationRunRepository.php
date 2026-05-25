<?php

class ChatGenerationRunRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureTable();
    }

    public function create(int $conversationId, int $userId, ?int $assistantMessageId = null, array $metadata = []): array {
        $now = app_now();
        $runId = $this->newRunId();
        $stmt = $this->pdo->prepare("INSERT INTO chat_generation_runs (run_id, conversation_id, assistant_message_id, user_id, status, metadata, created_at, updated_at)
            VALUES (:run_id, :conversation_id, :assistant_message_id, :user_id, 'running', :metadata, :created_at, :updated_at)");
        $stmt->execute([
            ':run_id' => $runId,
            ':conversation_id' => $conversationId,
            ':assistant_message_id' => $assistantMessageId,
            ':user_id' => $userId,
            ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return $this->find($runId, $userId) ?? [];
    }

    public function attachAssistantMessage(string $runId, int $userId, int $assistantMessageId): ?array {
        $stmt = $this->pdo->prepare("UPDATE chat_generation_runs SET assistant_message_id = :assistant_message_id, updated_at = :updated_at
            WHERE run_id = :run_id AND user_id = :user_id AND status = 'running'");
        $stmt->execute([
            ':assistant_message_id' => $assistantMessageId,
            ':updated_at' => app_now(),
            ':run_id' => $runId,
            ':user_id' => $userId,
        ]);
        return $this->find($runId, $userId);
    }

    public function requestStop(string $runId, int $userId): ?array {
        $stmt = $this->pdo->prepare("UPDATE chat_generation_runs SET status = 'stopping', updated_at = :updated_at
            WHERE run_id = :run_id AND user_id = :user_id AND status = 'running'");
        $stmt->execute([':updated_at' => app_now(), ':run_id' => $runId, ':user_id' => $userId]);
        return $this->find($runId, $userId);
    }

    public function markStatus(string $runId, int $userId, string $status): ?array {
        if (!in_array($status, ['running', 'stopping', 'stopped', 'completed', 'failed'], true)) {
            throw new InvalidArgumentException('Invalid generation status');
        }
        $stmt = $this->pdo->prepare('UPDATE chat_generation_runs SET status = :status, updated_at = :updated_at WHERE run_id = :run_id AND user_id = :user_id');
        $stmt->execute([':status' => $status, ':updated_at' => app_now(), ':run_id' => $runId, ':user_id' => $userId]);
        return $this->find($runId, $userId);
    }

    public function updateMetadata(string $runId, int $userId, array $metadata): ?array {
        $stmt = $this->pdo->prepare('UPDATE chat_generation_runs SET metadata = :metadata, updated_at = :updated_at WHERE run_id = :run_id AND user_id = :user_id');
        $stmt->execute([
            ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':updated_at' => app_now(),
            ':run_id' => $runId,
            ':user_id' => $userId,
        ]);
        return $this->find($runId, $userId);
    }

    public function isStopRequested(string $runId, int $userId): bool {
        $stmt = $this->pdo->prepare("SELECT status FROM chat_generation_runs WHERE run_id = :run_id AND user_id = :user_id LIMIT 1");
        $stmt->execute([':run_id' => $runId, ':user_id' => $userId]);
        return (string)$stmt->fetchColumn() === 'stopping';
    }

    public function find(string $runId, int $userId): ?array {
        $stmt = $this->pdo->prepare('SELECT run_id, conversation_id, assistant_message_id, user_id, status, metadata, created_at, updated_at FROM chat_generation_runs WHERE run_id = :run_id AND user_id = :user_id LIMIT 1');
        $stmt->execute([':run_id' => $runId, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function findActiveForConversation(int $conversationId, int $userId): ?array {
        $staleAfter = 300;
        $cutoff = date('Y-m-d H:i:s', time() - $staleAfter);
        $stmt = $this->pdo->prepare("SELECT run_id, conversation_id, assistant_message_id, user_id, status, metadata, created_at, updated_at
            FROM chat_generation_runs
            WHERE conversation_id = :conversation_id
              AND user_id = :user_id
              AND status IN ('running', 'stopping')
              AND updated_at >= :cutoff
            ORDER BY updated_at DESC
            LIMIT 1");
        $stmt->execute([
            ':conversation_id' => $conversationId,
            ':user_id' => $userId,
            ':cutoff' => $cutoff,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    private function ensureTable(): void {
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
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generation_runs_user_status ON chat_generation_runs(user_id, status, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generation_runs_conversation ON chat_generation_runs(conversation_id, user_id, updated_at)');
    }

    private function hydrate(array $row): array {
        foreach (['conversation_id', 'assistant_message_id', 'user_id'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int)$row[$key];
            }
        }
        $metadata = json_decode((string)($row['metadata'] ?? '{}'), true);
        $row['metadata'] = is_array($metadata) ? $metadata : [];
        return $row;
    }

    private function columnExists(string $table, string $column): bool {
        $stmt = $this->pdo->query('PRAGMA table_info(' . $table . ')');
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            if (($row['name'] ?? '') === $column) {
                return true;
            }
        }
        return false;
    }

    private function newRunId(): string {
        return bin2hex(random_bytes(16));
    }
}
