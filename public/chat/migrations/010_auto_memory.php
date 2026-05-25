<?php

return new class() {
    public function up(PDO $pdo): void {
        // chat_conversations 加 last_auto_memory_message_id 游标：每次自动记忆扫描后回填，
        // 后续 stream 完成时只扫描该游标之后的消息，避免重复提炼。
        $columns = $this->columns($pdo, 'chat_conversations');
        if (!in_array('last_auto_memory_message_id', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_conversations ADD COLUMN last_auto_memory_message_id INTEGER NOT NULL DEFAULT 0");
        }

        // 4 个全局设置项（仅在缺失时插入，不覆盖管理员已有取值）
        $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        foreach ([
            ['chat.auto_memory_enabled', 'true', 'boolean'],     // 总开关：默认开
            ['chat.auto_memory_min_new_messages', '6', 'integer'], // 触发阈值：累计 N 条新消息后扫一次
            ['chat.auto_memory_max_items_per_run', '5', 'integer'],// 单次最多新增 N 条记忆
            ['chat.auto_memory_quiet_seconds', '0', 'integer'],    // 安静期（秒）：assistant 完成后多久才允许扫；0=立即
        ] as $setting) {
            $insert->execute([':key' => $setting[0], ':value' => $setting[1], ':type' => $setting[2]]);
        }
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
