<?php

return new class() {
    public function up(PDO $pdo): void {
        $columns = $this->columns($pdo, 'chat_conversations');
        if (!in_array('summary_message_id', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_conversations ADD COLUMN summary_message_id INTEGER NOT NULL DEFAULT 0");
        }
        if (!in_array('summary_updated_at', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_conversations ADD COLUMN summary_updated_at TEXT DEFAULT NULL");
        }

        $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        foreach ([
            ['chat.summary_enabled', 'true', 'boolean'],
            ['chat.summary_trigger_messages', '30', 'integer'],
        ] as $setting) {
            $insert->execute([':key' => $setting[0], ':value' => $setting[1], ':type' => $setting[2]]);
        }
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DELETE FROM chat_settings WHERE setting_key IN ('chat.summary_enabled', 'chat.summary_trigger_messages')");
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
