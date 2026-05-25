<?php

class ChatMigrationRunner {
    private PDO $pdo;
    private string $migrationDir;

    public function __construct(PDO $pdo, ?string $migrationDir = null) {
        $this->pdo = $pdo;
        $resolvedDir = $migrationDir ?: realpath(__DIR__ . '/../migrations');
        if (!is_string($resolvedDir) || !is_dir($resolvedDir)) {
            throw new RuntimeException('聊天迁移目录不存在');
        }
        $this->migrationDir = $resolvedDir;
        $this->ensureTable();
    }

    public function status(): array {
        $executed = $this->getExecuted();
        $migrations = [];
        $pendingCount = 0;
        foreach ($this->allFiles() as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $isExecuted = isset($executed[$name]);
            $migrations[] = [
                'name' => $name,
                'executed' => $isExecuted,
                'executed_at' => $executed[$name] ?? null,
            ];
            if (!$isExecuted && $name !== '001_create_chat_schema') {
                $pendingCount++;
            }
        }
        return [
            'migrations' => $migrations,
            'total' => count($migrations),
            'pending_count' => $pendingCount,
        ];
    }

    public function runAll(): array {
        $executed = $this->getExecuted();
        $ran = [];
        foreach ($this->allFiles() as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            if ($name === '001_create_chat_schema' || isset($executed[$name])) {
                continue;
            }
            $this->runFile($file, $name);
            $ran[] = $name;
        }
        return $ran;
    }

    public function runSingle(string $name): string {
        $this->assertValidName($name);
        if ($name === '001_create_chat_schema') {
            throw new InvalidArgumentException('基线迁移不需要手动执行');
        }
        $executed = $this->getExecuted();
        if (isset($executed[$name])) {
            throw new InvalidArgumentException('迁移已执行过');
        }
        $file = $this->migrationDir . '/' . $name . '.php';
        if (!is_file($file)) {
            throw new InvalidArgumentException('迁移文件不存在');
        }
        $this->runFile($file, $name);
        return $name;
    }

    public function markExecuted(string $name): string {
        $this->assertValidName($name);
        if ($name === '001_create_chat_schema') {
            throw new InvalidArgumentException('基线迁移不需要标记');
        }
        $file = $this->migrationDir . '/' . $name . '.php';
        if (!is_file($file)) {
            throw new InvalidArgumentException('迁移文件不存在');
        }
        $stmt = $this->pdo->prepare('INSERT OR IGNORE INTO chat_schema_migrations (migration_name, executed_at) VALUES (:name, :executed_at)');
        $stmt->execute([':name' => $name, ':executed_at' => app_now()]);
        return $name;
    }

    public function markAllExecuted(): array {
        $executed = $this->getExecuted();
        $marked = [];
        foreach ($this->allFiles() as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            if ($name === '001_create_chat_schema' || isset($executed[$name])) {
                continue;
            }
            $this->markExecuted($name);
            $marked[] = $name;
        }
        return $marked;
    }

    public function rollbackLast(): string {
        $stmt = $this->pdo->query('SELECT migration_name FROM chat_schema_migrations ORDER BY id DESC LIMIT 1');
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('没有可回滚的迁移记录');
        }
        $name = (string)$row['migration_name'];
        if ($name === '001_create_chat_schema') {
            throw new RuntimeException('基线迁移不能从后台回滚');
        }
        $file = $this->migrationDir . '/' . $name . '.php';
        if (!is_file($file)) {
            throw new RuntimeException('迁移文件不存在');
        }
        $migration = require $file;
        if (!is_object($migration) || !method_exists($migration, 'down')) {
            throw new RuntimeException('迁移文件缺少 down 方法');
        }

        $this->pdo->beginTransaction();
        try {
            $migration->down($this->pdo);
            $delete = $this->pdo->prepare('DELETE FROM chat_schema_migrations WHERE migration_name = :name');
            $delete->execute([':name' => $name]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $name;
    }

    private function ensureTable(): void {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_schema_migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            migration_name TEXT NOT NULL UNIQUE,
            executed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $stmt = $this->pdo->prepare('INSERT OR IGNORE INTO chat_schema_migrations (migration_name, executed_at) VALUES (:name, :executed_at)');
        $stmt->execute([':name' => '001_create_chat_schema', ':executed_at' => app_now()]);
    }

    private function getExecuted(): array {
        $executed = [];
        $stmt = $this->pdo->query('SELECT migration_name, executed_at FROM chat_schema_migrations ORDER BY id');
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $executed[$row['migration_name']] = $row['executed_at'];
        }
        return $executed;
    }

    private function allFiles(): array {
        $files = glob($this->migrationDir . '/*.php') ?: [];
        sort($files);
        return $files;
    }

    private function runFile(string $file, string $name): void {
        $migration = require $file;
        if (!is_object($migration) || !method_exists($migration, 'up')) {
            throw new RuntimeException('迁移文件缺少 up 方法');
        }

        $this->pdo->beginTransaction();
        try {
            $migration->up($this->pdo);
            $stmt = $this->pdo->prepare('INSERT OR IGNORE INTO chat_schema_migrations (migration_name, executed_at) VALUES (:name, :executed_at)');
            $stmt->execute([':name' => $name, ':executed_at' => app_now()]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    private function assertValidName(string $name): void {
        if (!preg_match('/^\d{3}_[A-Za-z0-9_]+$/', $name)) {
            throw new InvalidArgumentException('无效的迁移名称');
        }
    }
}
