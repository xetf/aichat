<?php

return new class() {
    public function up(PDO $pdo): void {
        $cols = $this->columnNames($pdo, 'chat_ai_provider');

        if (!in_array('capabilities', $cols, true)) {
            $pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN capabilities TEXT NOT NULL DEFAULT '{}'");
        }
        if (!in_array('context_window', $cols, true)) {
            $pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN context_window INTEGER NOT NULL DEFAULT 0");
        }
        if (!in_array('max_output_tokens', $cols, true)) {
            $pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN max_output_tokens INTEGER NOT NULL DEFAULT 0");
        }
        if (!in_array('icon', $cols, true)) {
            $pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN icon TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('description', $cols, true)) {
            $pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN description TEXT NOT NULL DEFAULT ''");
        }

        // 给已有 provider 注入「按 model 名推断」的能力默认值，让升级后立刻可用。
        require_once __DIR__ . '/../classes/ChatModelPresets.php';
        $rows = $pdo->query("SELECT id, model, capabilities, context_window, max_output_tokens FROM chat_ai_provider")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $update = $pdo->prepare("UPDATE chat_ai_provider SET capabilities = :caps, context_window = :ctx, max_output_tokens = :mout WHERE id = :id");

        foreach ($rows as $row) {
            $existing = trim((string)($row['capabilities'] ?? ''));
            // 只在能力字段还是空对象 / 空字符串时才覆盖
            $needsFill = ($existing === '' || $existing === '{}' || $existing === 'null');
            if (!$needsFill) {
                continue;
            }

            $modelId = (string)($row['model'] ?? '');
            $hit = ChatModelPresets::detect($modelId);
            if ($hit && isset($hit['capabilities'])) {
                $caps = $hit['capabilities'];
                $ctxFromHit = (int)($caps['limits']['context_window'] ?? 0);
                $maxOutFromHit = (int)($caps['limits']['max_output_tokens'] ?? 0);
            } else {
                $caps = ChatModelPresets::baseDefaults();
                $ctxFromHit = 0;
                $maxOutFromHit = 0;
            }

            $update->execute([
                ':id' => (int)$row['id'],
                ':caps' => json_encode($caps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':ctx' => (int)($row['context_window'] ?? 0) > 0 ? (int)$row['context_window'] : $ctxFromHit,
                ':mout' => (int)($row['max_output_tokens'] ?? 0) > 0 ? (int)$row['max_output_tokens'] : $maxOutFromHit,
            ]);
        }
    }

    public function down(PDO $pdo): void {
        // SQLite 不支持 DROP COLUMN（旧版本），且数据丢失风险大；不实现回滚。
        // 如需回滚，请手动重建表。
    }

    private function columnNames(PDO $pdo, string $table): array {
        $cols = [];
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $cols[] = (string)$row['name'];
        }
        return $cols;
    }
};
