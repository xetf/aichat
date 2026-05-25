<?php

return new class() {
    public function up(PDO $pdo): void {
        if (!$this->columnExists($pdo, 'chat_ai_provider', 'frontend_sort_order')) {
            $pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN frontend_sort_order INTEGER NOT NULL DEFAULT 0");
        }

        $this->backfillFrontendOrder($pdo);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_provider_frontend_sort ON chat_ai_provider(frontend_sort_order, id)');
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_ai_provider_frontend_sort');
        // SQLite DROP COLUMN compatibility is intentionally avoided; the column is harmless if left in place.
    }

    private function backfillFrontendOrder(PDO $pdo): void {
        $total = (int)$pdo->query("SELECT COUNT(*) FROM chat_ai_provider")->fetchColumn();
        $configured = (int)$pdo->query("SELECT COUNT(*) FROM chat_ai_provider WHERE frontend_sort_order <> 0")->fetchColumn();
        if ($total > 1 && $configured > 0) {
            return;
        }

        $rows = $pdo->query("
            SELECT p.id
            FROM chat_ai_provider p
            LEFT JOIN chat_ai_vendor v ON v.id = p.vendor_id
            ORDER BY COALESCE(v.sort_order, 999999), p.sort_order, p.id
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $update = $pdo->prepare("UPDATE chat_ai_provider SET frontend_sort_order = :sort_order WHERE id = :id");
        foreach ($rows as $idx => $row) {
            $update->execute([
                ':sort_order' => $idx,
                ':id' => (int)$row['id'],
            ]);
        }
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            if ((string)$row['name'] === $column) {
                return true;
            }
        }
        return false;
    }
};
