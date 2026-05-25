<?php

return new class() {
    public function up(PDO $pdo): void {
        $columns = $this->columns($pdo, 'chat_memories');
        if (!in_array('governance_status', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN governance_status TEXT NOT NULL DEFAULT 'classified'");
        }
        $pdo->exec("UPDATE chat_memories SET governance_status = 'classified' WHERE governance_status IS NULL OR governance_status = ''");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_governance ON chat_memories(user_id, enabled, deleted_at, governance_status, updated_at)');
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_memories_user_governance');
    }

    private function columns(PDO $pdo, string $table): array {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        $columns = [];
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $columns[] = (string)$row['name'];
        }
        return $columns;
    }
};
