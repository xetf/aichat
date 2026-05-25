<?php

return new class() {
    public function up(PDO $pdo): void {
        $this->addColumn($pdo, 'chat_tools', 'status', "TEXT NOT NULL DEFAULT 'enabled'");
        $this->addColumn($pdo, 'chat_tools', 'requires_confirmation', 'INTEGER NOT NULL DEFAULT 0');
        $this->addColumn($pdo, 'chat_tools', 'max_context_chars', 'INTEGER NOT NULL DEFAULT 2000');
        $this->addColumn($pdo, 'chat_tools', 'summary_policy', "TEXT NOT NULL DEFAULT 'auto'");

        $this->addColumn($pdo, 'chat_agent_runs', 'max_tool_calls', 'INTEGER NOT NULL DEFAULT 6');
        $this->addColumn($pdo, 'chat_agent_runs', 'total_timeout_seconds', 'INTEGER NOT NULL DEFAULT 90');

        $this->addColumn($pdo, 'chat_tool_runs', 'result_summary', "TEXT NOT NULL DEFAULT ''");
        $this->addColumn($pdo, 'chat_tool_runs', 'file_id', 'INTEGER NOT NULL DEFAULT 0');
        $this->addColumn($pdo, 'chat_tool_runs', 'context_injected', 'INTEGER NOT NULL DEFAULT 0');
        $this->addColumn($pdo, 'chat_tool_runs', 'context_chars', 'INTEGER NOT NULL DEFAULT 0');

        $pdo->exec("UPDATE chat_tools SET status = 'enabled' WHERE status IS NULL OR status = ''");
        $pdo->exec("UPDATE chat_tools SET max_context_chars = 2000 WHERE max_context_chars IS NULL OR max_context_chars <= 0");
        $pdo->exec("UPDATE chat_tools SET summary_policy = 'auto' WHERE summary_policy IS NULL OR summary_policy = ''");

        $this->insertSetting($pdo, 'chat.agent_enabled', 'false', 'boolean');
        $this->insertSetting($pdo, 'chat.agent_max_tool_calls', '6', 'integer');
        $this->insertSetting($pdo, 'chat.agent_total_timeout_seconds', '90', 'integer');
        $this->insertSetting($pdo, 'chat.agent_duplicate_call_limit', '1', 'integer');
        $this->insertSetting($pdo, 'chat.agent_retry_count', '1', 'integer');
        $this->insertSetting($pdo, 'chat.agent_tool_context_chars', '2000', 'integer');
        $this->insertSetting($pdo, 'chat.agent_single_tool_timeout_seconds', '10', 'integer');
        $this->insertSetting($pdo, 'chat.http_tool_block_private_ips', 'true', 'boolean');
        $this->insertSetting($pdo, 'chat.http_tool_port_allowlist', '80,443', 'string');
        $this->insertSetting($pdo, 'chat.http_tool_timeout_seconds', '10', 'integer');
        $this->insertSetting($pdo, 'chat.http_tool_max_response_bytes', '5242880', 'integer');
        $this->insertSetting($pdo, 'chat.http_tool_allow_redirects', 'false', 'boolean');
        $this->insertSetting($pdo, 'chat.http_tool_max_redirects', '0', 'integer');
    }

    public function down(PDO $pdo): void {
        // SQLite column drops would require table rebuilds. Keep the data for safe rollback.
    }

    private function addColumn(PDO $pdo, string $table, string $column, string $definition): void {
        if ($this->columnExists($pdo, $table, $column)) {
            return;
        }
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool {
        try {
            $rows = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return false;
        }
        foreach ($rows as $row) {
            if (strcasecmp((string)($row['name'] ?? ''), $column) === 0) {
                return true;
            }
        }
        return false;
    }

    private function insertSetting(PDO $pdo, string $key, string $value, string $type): void {
        $stmt = $pdo->prepare('INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)');
        $stmt->execute([
            ':key' => $key,
            ':value' => $value,
            ':type' => $type,
        ]);
    }
};
