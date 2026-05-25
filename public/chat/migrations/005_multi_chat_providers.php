<?php

return new class() {
    public function up(PDO $pdo): void {
        // 旧表 chat_ai_provider 有 CHECK(id = 1) 限制，需重建以放开。
        // 同时新增 is_default、is_visible 字段，并补默认排序。
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_ai_provider_new (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL DEFAULT '聊天模型',
            provider_type TEXT NOT NULL DEFAULT 'openai_compatible',
            base_url TEXT NOT NULL DEFAULT '',
            api_key TEXT NOT NULL DEFAULT '',
            model TEXT NOT NULL DEFAULT '',
            extra_params TEXT NOT NULL DEFAULT '{}',
            extra_headers TEXT NOT NULL DEFAULT '{}',
            reasoning_effort TEXT NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            is_default INTEGER NOT NULL DEFAULT 0,
            is_visible INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            updated_by INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        // 复制旧数据。如果旧表存在且有数据，把 id=1 标记为默认。
        $rows = [];
        try {
            $rows = $pdo->query("SELECT * FROM chat_ai_provider")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $rows = [];
        }

        if (!empty($rows)) {
            $insert = $pdo->prepare("INSERT INTO chat_ai_provider_new
                (id, name, provider_type, base_url, api_key, model, extra_params, extra_headers, reasoning_effort, is_active, is_default, is_visible, sort_order, updated_by, created_at, updated_at)
                VALUES (:id, :name, :provider_type, :base_url, :api_key, :model, :extra_params, :extra_headers, :reasoning_effort, :is_active, :is_default, :is_visible, :sort_order, :updated_by, :created_at, :updated_at)");
            $idx = 0;
            foreach ($rows as $row) {
                $insert->execute([
                    ':id' => (int)($row['id'] ?? 1),
                    ':name' => (string)($row['name'] ?? '聊天模型'),
                    ':provider_type' => (string)($row['provider_type'] ?? 'openai_compatible'),
                    ':base_url' => (string)($row['base_url'] ?? ''),
                    ':api_key' => (string)($row['api_key'] ?? ''),
                    ':model' => (string)($row['model'] ?? ''),
                    ':extra_params' => (string)($row['extra_params'] ?? '{}'),
                    ':extra_headers' => (string)($row['extra_headers'] ?? '{}'),
                    ':reasoning_effort' => (string)($row['reasoning_effort'] ?? ''),
                    ':is_active' => (int)($row['is_active'] ?? 1),
                    ':is_default' => 1, // 旧表只可能有一行，迁移后置默认
                    ':is_visible' => 1,
                    ':sort_order' => $idx++,
                    ':updated_by' => $row['updated_by'] ?? null,
                    ':created_at' => (string)($row['created_at'] ?? app_now()),
                    ':updated_at' => (string)($row['updated_at'] ?? app_now()),
                ]);
            }
        }

        $pdo->exec('DROP TABLE IF EXISTS chat_ai_provider');
        $pdo->exec('ALTER TABLE chat_ai_provider_new RENAME TO chat_ai_provider');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_provider_visible ON chat_ai_provider(is_visible, is_active, sort_order, id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_provider_default ON chat_ai_provider(is_default)');

        // 旧的 chat.alt_models 设置已废弃（数据保留但前端不再使用）。
    }

    public function down(PDO $pdo): void {
        // 把多行折叠回单行：保留默认那一行作为 id=1。
        $defaultRow = null;
        try {
            $defaultRow = $pdo->query("SELECT * FROM chat_ai_provider WHERE is_default = 1 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$defaultRow) {
                $defaultRow = $pdo->query("SELECT * FROM chat_ai_provider ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            }
        } catch (Throwable $e) {
            $defaultRow = null;
        }

        $pdo->exec('DROP INDEX IF EXISTS idx_chat_ai_provider_visible');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_ai_provider_default');
        $pdo->exec('DROP TABLE IF EXISTS chat_ai_provider');
        $pdo->exec("CREATE TABLE chat_ai_provider (
            id INTEGER PRIMARY KEY CHECK(id = 1),
            name TEXT NOT NULL DEFAULT '聊天模型',
            provider_type TEXT NOT NULL DEFAULT 'openai_compatible',
            base_url TEXT NOT NULL DEFAULT '',
            api_key TEXT NOT NULL DEFAULT '',
            model TEXT NOT NULL DEFAULT '',
            extra_params TEXT NOT NULL DEFAULT '{}',
            extra_headers TEXT NOT NULL DEFAULT '{}',
            reasoning_effort TEXT NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            updated_by INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        if ($defaultRow) {
            $insert = $pdo->prepare("INSERT INTO chat_ai_provider
                (id, name, provider_type, base_url, api_key, model, extra_params, extra_headers, reasoning_effort, is_active, updated_by, created_at, updated_at)
                VALUES (1, :name, :provider_type, :base_url, :api_key, :model, :extra_params, :extra_headers, :reasoning_effort, :is_active, :updated_by, :created_at, :updated_at)");
            $insert->execute([
                ':name' => (string)($defaultRow['name'] ?? '聊天模型'),
                ':provider_type' => (string)($defaultRow['provider_type'] ?? 'openai_compatible'),
                ':base_url' => (string)($defaultRow['base_url'] ?? ''),
                ':api_key' => (string)($defaultRow['api_key'] ?? ''),
                ':model' => (string)($defaultRow['model'] ?? ''),
                ':extra_params' => (string)($defaultRow['extra_params'] ?? '{}'),
                ':extra_headers' => (string)($defaultRow['extra_headers'] ?? '{}'),
                ':reasoning_effort' => (string)($defaultRow['reasoning_effort'] ?? ''),
                ':is_active' => (int)($defaultRow['is_active'] ?? 1),
                ':updated_by' => $defaultRow['updated_by'] ?? null,
                ':created_at' => (string)($defaultRow['created_at'] ?? app_now()),
                ':updated_at' => (string)($defaultRow['updated_at'] ?? app_now()),
            ]);
        }
    }
};
