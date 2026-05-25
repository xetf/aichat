<?php

return new class() {
    public function up(PDO $pdo): void {
        $columns = $this->columns($pdo, 'chat_messages');
        $add = function (string $name, string $sql) use ($pdo, &$columns): void {
            if (!in_array($name, $columns, true)) {
                $pdo->exec($sql);
                $columns[] = $name;
            }
        };

        $add('version_group_id', "ALTER TABLE chat_messages ADD COLUMN version_group_id INTEGER NOT NULL DEFAULT 0");
        $add('version_index', "ALTER TABLE chat_messages ADD COLUMN version_index INTEGER NOT NULL DEFAULT 1");
        $add('is_active_version', "ALTER TABLE chat_messages ADD COLUMN is_active_version INTEGER NOT NULL DEFAULT 1");
        $add('parent_user_message_id', "ALTER TABLE chat_messages ADD COLUMN parent_user_message_id INTEGER NOT NULL DEFAULT 0");
        $add('sort_order', "ALTER TABLE chat_messages ADD COLUMN sort_order REAL NOT NULL DEFAULT 0");
        $add('deleted_at', "ALTER TABLE chat_messages ADD COLUMN deleted_at TEXT DEFAULT NULL");

        $pdo->exec("UPDATE chat_messages SET version_group_id = id WHERE version_group_id = 0");
        $pdo->exec("UPDATE chat_messages SET sort_order = id * 10 WHERE sort_order = 0");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_chat_messages_active_order ON chat_messages(conversation_id, user_id, deleted_at, sort_order, id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_chat_messages_version_group ON chat_messages(user_id, conversation_id, version_group_id, version_index)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_chat_messages_parent_user ON chat_messages(parent_user_message_id, user_id)");
    }

    private function columns(PDO $pdo, string $table): array {
        $stmt = $pdo->query("PRAGMA table_info({$table})");
        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols[] = (string)$row['name'];
        }
        return $cols;
    }
};
