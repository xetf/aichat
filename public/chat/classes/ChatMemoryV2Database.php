<?php

class ChatMemoryV2Database {
    private static ?self $instance = null;
    private PDO $pdo;

    private function __construct(?string $dbPath = null) {
        $dataDir = APP_PRIVATE_ROOT . '/data';
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0755, true);
        }
        $path = $dbPath ?: $dataDir . '/chat_memory.sqlite';
        $this->pdo = new PDO('sqlite:' . $path);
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

    public static function open(?string $dbPath = null): self {
        return new self($dbPath);
    }

    public function getPDO(): PDO {
        return $this->pdo;
    }

    private function migrate(): void {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS memory_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            content TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','pending','archived','deleted')),
            kind TEXT NOT NULL DEFAULT 'other',
            source TEXT NOT NULL DEFAULT 'manual',
            confidence REAL NOT NULL DEFAULT 0.8,
            importance INTEGER NOT NULL DEFAULT 0,
            legacy_memory_id INTEGER NOT NULL DEFAULT 0,
            created_by TEXT NOT NULL DEFAULT 'user',
            archived_at TEXT DEFAULT NULL,
            deleted_at TEXT DEFAULT NULL,
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS memory_embeddings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            memory_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            embedding BLOB NOT NULL,
            embedding_model TEXT NOT NULL,
            embedding_dim INTEGER NOT NULL DEFAULT 0,
            content_hash TEXT NOT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY(memory_id) REFERENCES memory_items(id) ON DELETE CASCADE
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS memory_change_suggestions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            action TEXT NOT NULL DEFAULT 'create',
            status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','accepted','rejected','applied','skipped')),
            content TEXT NOT NULL DEFAULT '',
            target_memory_id INTEGER NOT NULL DEFAULT 0,
            related_memory_ids TEXT NOT NULL DEFAULT '[]',
            confidence REAL NOT NULL DEFAULT 0.0,
            reason TEXT NOT NULL DEFAULT '',
            payload TEXT NOT NULL DEFAULT '{}',
            source TEXT NOT NULL DEFAULT 'agent',
            model TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            applied_at TEXT DEFAULT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS memory_change_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            action TEXT NOT NULL,
            memory_id INTEGER NOT NULL DEFAULT 0,
            suggestion_id INTEGER NOT NULL DEFAULT 0,
            before_json TEXT NOT NULL DEFAULT '{}',
            after_json TEXT NOT NULL DEFAULT '{}',
            metadata TEXT NOT NULL DEFAULT '{}',
            created_at TEXT NOT NULL
        )");

        $this->pdo->exec("CREATE TABLE IF NOT EXISTS memory_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job_type TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','running','completed','failed','cancelled')),
            payload TEXT NOT NULL DEFAULT '{}',
            result TEXT NOT NULL DEFAULT '{}',
            error_message TEXT NOT NULL DEFAULT '',
            started_at TEXT DEFAULT NULL,
            finished_at TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_memory_items_user_status ON memory_items(user_id, status, deleted_at, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_memory_items_legacy ON memory_items(user_id, legacy_memory_id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_memory_items_source ON memory_items(user_id, source, status, updated_at)');
        $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_memory_embeddings_unique ON memory_embeddings(memory_id, embedding_model)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_memory_embeddings_user_model ON memory_embeddings(user_id, embedding_model, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_memory_suggestions_user_status ON memory_change_suggestions(user_id, status, updated_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_memory_change_log_user ON memory_change_log(user_id, created_at)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_memory_jobs_status ON memory_jobs(job_type, status, updated_at)');
    }
}
