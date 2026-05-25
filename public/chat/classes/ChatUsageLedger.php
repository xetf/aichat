<?php

class ChatUsageLedger {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureDetailTable();
    }

    public function record(?int $userId, array $context = []): void {
        if ($userId === null) {
            return;
        }
        $callType = $this->normalizeCallType((string)($context['call_type'] ?? 'chat'));
        $this->upsertTotal($userId, $callType);
        $this->upsertDaily($userId, $callType);
        $this->insertEvent($userId, $callType, $context);
    }

    private function upsertTotal(int $userId, string $callType): void {
        $stmt = $this->pdo->prepare("INSERT INTO chat_usage_totals (user_id, call_type, call_count, updated_at)
            VALUES (:user_id, :call_type, 1, :updated_at)
            ON CONFLICT(user_id, call_type) DO UPDATE SET call_count = call_count + 1, updated_at = :updated_at2");
        $now = app_now();
        $stmt->execute([
            ':user_id' => $userId,
            ':call_type' => $callType,
            ':updated_at' => $now,
            ':updated_at2' => $now,
        ]);
    }

    private function upsertDaily(int $userId, string $callType): void {
        $stmt = $this->pdo->prepare("INSERT INTO chat_usage_daily (stat_date, user_id, call_type, call_count)
            VALUES (:stat_date, :user_id, :call_type, 1)
            ON CONFLICT(stat_date, user_id, call_type) DO UPDATE SET call_count = call_count + 1");
        $stmt->execute([
            ':stat_date' => app_today(),
            ':user_id' => $userId,
            ':call_type' => $callType,
        ]);
    }

    private function insertEvent(int $userId, string $callType, array $context): void {
        $provider = is_array($context['provider'] ?? null) ? $context['provider'] : [];
        $metadata = is_array($context['metadata'] ?? null) ? $context['metadata'] : [];
        $metadata = array_merge($metadata, [
            'reasoning' => !empty($context['reasoning']),
            'status' => (string)($context['status'] ?? 'completed'),
        ]);
        $stmt = $this->pdo->prepare("INSERT INTO chat_usage_events
            (stat_date, user_id, conversation_id, message_id, provider_id, provider_name, provider_type, model, call_type, status, prompt_tokens, completion_tokens, total_tokens, metadata, created_at)
            VALUES (:stat_date, :user_id, :conversation_id, :message_id, :provider_id, :provider_name, :provider_type, :model, :call_type, :status, :prompt_tokens, :completion_tokens, :total_tokens, :metadata, :created_at)");
        $stmt->execute([
            ':stat_date' => app_today(),
            ':user_id' => $userId,
            ':conversation_id' => (int)($context['conversation_id'] ?? 0),
            ':message_id' => (int)($context['message_id'] ?? 0),
            ':provider_id' => (int)($context['provider_id'] ?? ($provider['id'] ?? 0)),
            ':provider_name' => mb_substr((string)($context['provider_name'] ?? ($provider['name'] ?? '')), 0, 120),
            ':provider_type' => mb_substr((string)($context['provider_type'] ?? ($provider['provider_type'] ?? '')), 0, 80),
            ':model' => mb_substr((string)($context['model'] ?? ($provider['model'] ?? '')), 0, 160),
            ':call_type' => $callType,
            ':status' => mb_substr((string)($context['status'] ?? 'completed'), 0, 32),
            ':prompt_tokens' => max(0, (int)($context['prompt_tokens'] ?? 0)),
            ':completion_tokens' => max(0, (int)($context['completion_tokens'] ?? 0)),
            ':total_tokens' => max(0, (int)($context['total_tokens'] ?? 0)),
            ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':created_at' => app_now(),
        ]);
        $this->pruneOldEvents();
    }

    private function normalizeCallType(string $callType): string {
        $callType = trim($callType);
        if ($callType === '') {
            return 'chat';
        }
        if (!preg_match('/^[a-zA-Z0-9_\-]{1,40}$/', $callType)) {
            return 'chat';
        }
        return $callType;
    }

    private function ensureDetailTable(): void {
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
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_date_user ON chat_usage_events(stat_date, user_id, created_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_model ON chat_usage_events(stat_date, model, provider_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_usage_events_created ON chat_usage_events(created_at)');
    }

    private function pruneOldEvents(): void {
        $this->pdo->exec('DELETE FROM chat_usage_events WHERE id NOT IN (SELECT id FROM chat_usage_events ORDER BY id DESC LIMIT 300)');
    }
}
