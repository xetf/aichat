<?php

return new class() {
    public function up(PDO $pdo): void {
        $this->rebuild($pdo, true);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_user_model_visibility_user ON chat_user_model_visibility(user_id, scope_type, scope_id)');
    }

    public function down(PDO $pdo): void {
        $this->rebuild($pdo, false);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_user_model_visibility_user ON chat_user_model_visibility(user_id, scope_type, scope_id)');
    }

    private function rebuild(PDO $pdo, bool $withAllow): void {
        $check = $withAllow ? "CHECK(visibility IN ('deny', 'allow'))" : "CHECK(visibility IN ('deny'))";
        $unique = $withAllow ? 'UNIQUE(user_id, scope_type, scope_id, visibility)' : 'UNIQUE(user_id, scope_type, scope_id)';
        $where = $withAllow ? "visibility IN ('deny', 'allow')" : "visibility = 'deny'";

        $rows = $pdo->query("SELECT id, user_id, scope_type, scope_id, visibility, created_at, updated_at FROM chat_user_model_visibility WHERE {$where} ORDER BY id")
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $startedTransaction = !$pdo->inTransaction();
        if ($startedTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->exec('DROP TABLE IF EXISTS chat_user_model_visibility_new');
            $pdo->exec("CREATE TABLE chat_user_model_visibility_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                scope_type TEXT NOT NULL CHECK(scope_type IN ('vendor', 'model')),
                scope_id INTEGER NOT NULL,
                visibility TEXT NOT NULL DEFAULT 'deny' {$check},
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                {$unique}
            )");

            $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_user_model_visibility_new
                (id, user_id, scope_type, scope_id, visibility, created_at, updated_at)
                VALUES (:id, :user_id, :scope_type, :scope_id, :visibility, :created_at, :updated_at)");
            foreach ($rows as $row) {
                $insert->execute([
                    ':id' => (int)($row['id'] ?? 0),
                    ':user_id' => (int)($row['user_id'] ?? 0),
                    ':scope_type' => (string)($row['scope_type'] ?? 'model'),
                    ':scope_id' => (int)($row['scope_id'] ?? 0),
                    ':visibility' => (string)($row['visibility'] ?? 'deny'),
                    ':created_at' => (string)($row['created_at'] ?? date('Y-m-d H:i:s')),
                    ':updated_at' => (string)($row['updated_at'] ?? date('Y-m-d H:i:s')),
                ]);
            }

            $pdo->exec('DROP TABLE chat_user_model_visibility');
            $pdo->exec('ALTER TABLE chat_user_model_visibility_new RENAME TO chat_user_model_visibility');
            if ($startedTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS chat_user_model_visibility_new');
            throw $e;
        }
    }
};
