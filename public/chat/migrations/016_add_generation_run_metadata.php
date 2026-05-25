<?php

return new class() {
    public function up(PDO $pdo): void {
        $cols = $pdo->query('PRAGMA table_info(chat_generation_runs)')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($cols as $col) {
            if (($col['name'] ?? '') === 'metadata') {
                return;
            }
        }
        $pdo->exec("ALTER TABLE chat_generation_runs ADD COLUMN metadata TEXT NOT NULL DEFAULT '{}'");
    }

    public function down(PDO $pdo): void {
        // SQLite DROP COLUMN support is version-dependent; keep rollback non-destructive.
    }
};
