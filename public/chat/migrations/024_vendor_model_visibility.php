<?php

return new class() {
    public function up(PDO $pdo): void {
        $now = app_now();
        $this->rebuildLegacySingleProviderTableIfNeeded($pdo);

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_ai_vendor (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL DEFAULT '',
            provider_type TEXT NOT NULL DEFAULT 'openai_compatible',
            base_url TEXT NOT NULL DEFAULT '',
            api_key TEXT NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            is_visible INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            updated_by INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");

        if (!$this->columnExists($pdo, 'chat_ai_provider', 'vendor_id')) {
            $pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN vendor_id INTEGER NOT NULL DEFAULT 0");
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_user_model_visibility (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            scope_type TEXT NOT NULL CHECK(scope_type IN ('vendor', 'model')),
            scope_id INTEGER NOT NULL,
            visibility TEXT NOT NULL DEFAULT 'deny' CHECK(visibility IN ('deny')),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE(user_id, scope_type, scope_id)
        )");

        $this->backfillVendors($pdo, $now);

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_vendor_sort ON chat_ai_vendor(sort_order, id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_vendor_base_url ON chat_ai_vendor(base_url)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_provider_vendor_sort ON chat_ai_provider(vendor_id, sort_order, id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_user_model_visibility_user ON chat_user_model_visibility(user_id, scope_type, scope_id)');
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP TABLE IF EXISTS chat_user_model_visibility');
        $pdo->exec('DROP TABLE IF EXISTS chat_ai_vendor');
        // SQLite cannot drop vendor_id in a portable way, so the additive column is kept.
    }

    private function rebuildLegacySingleProviderTableIfNeeded(PDO $pdo): void {
        $stmt = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'chat_ai_provider'");
        $sql = (string)($stmt->fetchColumn() ?: '');
        $stmt->closeCursor();
        if ($sql === '' || stripos(preg_replace('/\s+/', '', $sql), 'CHECK(id=1)') === false) {
            return;
        }

        $columns = $this->columnNames($pdo, 'chat_ai_provider');
        $rows = $pdo->query("SELECT * FROM chat_ai_provider ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $startedTransaction = !$pdo->inTransaction();
        if ($startedTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->exec("CREATE TABLE chat_ai_provider_vendor_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                vendor_id INTEGER NOT NULL DEFAULT 0,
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
                capabilities TEXT NOT NULL DEFAULT '{}',
                context_window INTEGER NOT NULL DEFAULT 0,
                max_output_tokens INTEGER NOT NULL DEFAULT 0,
                icon TEXT NOT NULL DEFAULT '',
                description TEXT NOT NULL DEFAULT '',
                updated_by INTEGER DEFAULT NULL,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )");

            $insert = $pdo->prepare("INSERT INTO chat_ai_provider_vendor_new
                (id, vendor_id, name, provider_type, base_url, api_key, model, extra_params, extra_headers, reasoning_effort, is_active, is_default, is_visible, sort_order, capabilities, context_window, max_output_tokens, icon, description, updated_by, created_at, updated_at)
                VALUES (:id, :vendor_id, :name, :provider_type, :base_url, :api_key, :model, :extra_params, :extra_headers, :reasoning_effort, :is_active, :is_default, :is_visible, :sort_order, :capabilities, :context_window, :max_output_tokens, :icon, :description, :updated_by, :created_at, :updated_at)");
            foreach ($rows as $idx => $row) {
                $insert->execute([
                    ':id' => (int)($row['id'] ?? 0) ?: null,
                    ':vendor_id' => in_array('vendor_id', $columns, true) ? (int)($row['vendor_id'] ?? 0) : 0,
                    ':name' => (string)($row['name'] ?? '聊天模型'),
                    ':provider_type' => (string)($row['provider_type'] ?? 'openai_compatible'),
                    ':base_url' => (string)($row['base_url'] ?? ''),
                    ':api_key' => (string)($row['api_key'] ?? ''),
                    ':model' => (string)($row['model'] ?? ''),
                    ':extra_params' => (string)($row['extra_params'] ?? '{}'),
                    ':extra_headers' => (string)($row['extra_headers'] ?? '{}'),
                    ':reasoning_effort' => (string)($row['reasoning_effort'] ?? ''),
                    ':is_active' => (int)($row['is_active'] ?? 1),
                    ':is_default' => in_array('is_default', $columns, true) ? (int)($row['is_default'] ?? 0) : ($idx === 0 ? 1 : 0),
                    ':is_visible' => in_array('is_visible', $columns, true) ? (int)($row['is_visible'] ?? 1) : 1,
                    ':sort_order' => in_array('sort_order', $columns, true) ? (int)($row['sort_order'] ?? $idx) : $idx,
                    ':capabilities' => in_array('capabilities', $columns, true) ? (string)($row['capabilities'] ?? '{}') : '{}',
                    ':context_window' => in_array('context_window', $columns, true) ? (int)($row['context_window'] ?? 0) : 0,
                    ':max_output_tokens' => in_array('max_output_tokens', $columns, true) ? (int)($row['max_output_tokens'] ?? 0) : 0,
                    ':icon' => in_array('icon', $columns, true) ? (string)($row['icon'] ?? '') : '',
                    ':description' => in_array('description', $columns, true) ? (string)($row['description'] ?? '') : '',
                    ':updated_by' => $row['updated_by'] ?? null,
                    ':created_at' => (string)($row['created_at'] ?? app_now()),
                    ':updated_at' => (string)($row['updated_at'] ?? app_now()),
                ]);
            }

            $pdo->exec('DROP TABLE chat_ai_provider');
            $pdo->exec('ALTER TABLE chat_ai_provider_vendor_new RENAME TO chat_ai_provider');
            if ($startedTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('DROP TABLE IF EXISTS chat_ai_provider_vendor_new');
            throw $e;
        }
    }

    private function backfillVendors(PDO $pdo, string $now): void {
        $rows = $pdo->query("SELECT * FROM chat_ai_provider WHERE vendor_id = 0 OR vendor_id IS NULL ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (empty($rows)) {
            return;
        }

        $vendorByKey = [];
        foreach ($pdo->query("SELECT id, base_url FROM chat_ai_vendor")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $vendor) {
            $vendorByKey[$this->vendorKey((string)($vendor['base_url'] ?? ''))] = (int)$vendor['id'];
        }

        $insertVendor = $pdo->prepare("INSERT INTO chat_ai_vendor
            (name, provider_type, base_url, api_key, is_active, is_visible, sort_order, updated_by, created_at, updated_at)
            VALUES (:name, :provider_type, :base_url, :api_key, :is_active, :is_visible, :sort_order, :updated_by, :created_at, :updated_at)");
        $updateProvider = $pdo->prepare("UPDATE chat_ai_provider SET vendor_id = :vendor_id WHERE id = :id");

        foreach ($rows as $row) {
            $baseUrl = $this->normalizeBaseUrl((string)($row['base_url'] ?? ''));
            $key = $this->vendorKey($baseUrl);
            if ($key === '') {
                $key = '__provider_' . (int)($row['id'] ?? 0);
            }

            if (!isset($vendorByKey[$key])) {
                $insertVendor->execute([
                    ':name' => $this->vendorNameFromUrl($baseUrl) ?: (string)($row['name'] ?? '默认厂商'),
                    ':provider_type' => (string)($row['provider_type'] ?? 'openai_compatible'),
                    ':base_url' => $baseUrl,
                    ':api_key' => (string)($row['api_key'] ?? ''),
                    ':is_active' => 1,
                    ':is_visible' => 1,
                    ':sort_order' => count($vendorByKey),
                    ':updated_by' => $row['updated_by'] ?? null,
                    ':created_at' => (string)($row['created_at'] ?? $now),
                    ':updated_at' => (string)($row['updated_at'] ?? $now),
                ]);
                $vendorByKey[$key] = (int)$pdo->lastInsertId();
            }

            $updateProvider->execute([
                ':vendor_id' => $vendorByKey[$key],
                ':id' => (int)$row['id'],
            ]);
        }
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool {
        return in_array($column, $this->columnNames($pdo, $table), true);
    }

    private function columnNames(PDO $pdo, string $table): array {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        $columns = [];
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $columns[] = (string)$row['name'];
        }
        return $columns;
    }

    private function normalizeBaseUrl(string $baseUrl): string {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === '') {
            return '';
        }
        if (!class_exists('LlmUrlResolver')) {
            $path = defined('API_DIR') ? API_DIR . '/classes/LlmUrlResolver.php' : __DIR__ . '/../../api/classes/LlmUrlResolver.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
        return class_exists('LlmUrlResolver')
            ? LlmUrlResolver::normalize($baseUrl)
            : (preg_replace('#(?<!:)/+$#', '', $baseUrl) ?? $baseUrl);
    }

    private function vendorKey(string $baseUrl): string {
        return strtolower($this->normalizeBaseUrl($baseUrl));
    }

    private function vendorNameFromUrl(string $baseUrl): string {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            return $host;
        }
        return $baseUrl !== '' ? $baseUrl : '默认厂商';
    }
};
