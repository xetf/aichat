<?php

class ChatGeneratedFileRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureTable();
    }

    public function create(array $data): array {
        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT INTO chat_generated_files
            (user_id, conversation_id, message_id, agent_run_id, tool_run_id, file_name, file_path, file_url, mime_type, size_bytes, checksum, visibility, metadata, created_at, expires_at, deleted_at)
            VALUES (:user_id, :conversation_id, :message_id, :agent_run_id, :tool_run_id, :file_name, :file_path, :file_url, :mime_type, :size_bytes, :checksum, :visibility, :metadata, :created_at, :expires_at, NULL)");
        $stmt->execute([
            ':user_id' => (int)($data['user_id'] ?? 0),
            ':conversation_id' => (int)($data['conversation_id'] ?? 0),
            ':message_id' => (int)($data['message_id'] ?? 0),
            ':agent_run_id' => (string)($data['agent_run_id'] ?? ''),
            ':tool_run_id' => (int)($data['tool_run_id'] ?? 0),
            ':file_name' => (string)($data['file_name'] ?? ''),
            ':file_path' => (string)($data['file_path'] ?? ''),
            ':file_url' => (string)($data['file_url'] ?? ''),
            ':mime_type' => (string)($data['mime_type'] ?? ''),
            ':size_bytes' => (int)($data['size_bytes'] ?? 0),
            ':checksum' => (string)($data['checksum'] ?? ''),
            ':visibility' => (string)($data['visibility'] ?? 'private'),
            ':metadata' => json_encode($data['metadata'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':created_at' => $now,
            ':expires_at' => $data['expires_at'] ?? null,
        ]);
        return $this->findForUser((int)$this->pdo->lastInsertId(), (int)($data['user_id'] ?? 0)) ?? [];
    }

    public function updateStorage(int $id, int $userId, string $filePath, string $fileUrl, int $sizeBytes, string $checksum): ?array {
        $stmt = $this->pdo->prepare('UPDATE chat_generated_files SET file_path = :file_path, file_url = :file_url, size_bytes = :size_bytes, checksum = :checksum WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL');
        $stmt->execute([
            ':file_path' => $filePath,
            ':file_url' => $fileUrl,
            ':size_bytes' => max(0, $sizeBytes),
            ':checksum' => $checksum,
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $this->findForUser($id, $userId);
    }

    public function softDelete(int $id): void {
        $stmt = $this->pdo->prepare('UPDATE chat_generated_files SET deleted_at = :deleted_at WHERE id = :id');
        $stmt->execute([':deleted_at' => app_now(), ':id' => $id]);
    }

    public function findForUser(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM chat_generated_files WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    private function ensureTable(): void {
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
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_generated_files_user ON chat_generated_files(user_id, deleted_at, created_at)');
    }

    private function hydrate(array $row): array {
        $decoded = json_decode((string)($row['metadata'] ?? '{}'), true);
        $row['metadata'] = is_array($decoded) ? $decoded : [];
        foreach (['id', 'user_id', 'conversation_id', 'message_id', 'tool_run_id', 'size_bytes'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int)$row[$key];
            }
        }
        return $row;
    }
}
