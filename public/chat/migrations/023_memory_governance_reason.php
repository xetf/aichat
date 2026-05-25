<?php

return new class() {
    public function up(PDO $pdo): void {
        $columns = $this->columns($pdo, 'chat_memories');
        $add = [
            'governance_reason' => "ALTER TABLE chat_memories ADD COLUMN governance_reason TEXT NOT NULL DEFAULT ''",
            'governance_evidence' => "ALTER TABLE chat_memories ADD COLUMN governance_evidence TEXT NOT NULL DEFAULT ''",
            'governance_model' => "ALTER TABLE chat_memories ADD COLUMN governance_model TEXT NOT NULL DEFAULT ''",
            'governance_updated_at' => "ALTER TABLE chat_memories ADD COLUMN governance_updated_at TEXT DEFAULT NULL",
        ];
        foreach ($add as $column => $sql) {
            if (!in_array($column, $columns, true)) {
                $pdo->exec($sql);
            }
        }
    }

    public function down(PDO $pdo): void {
        // SQLite cannot drop columns in a portable way; keep additive metadata columns.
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
