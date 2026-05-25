<?php

require_once __DIR__ . '/ChatModelPresets.php';
require_once __DIR__ . '/ChatProviderEndpointResolver.php';

class ChatSettingsRepository {
    private PDO $pdo;
    private static bool $providerSchemaChecked = false;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function getAll(bool $withSecret = false): array {
        $this->ensureDefaults();
        $stmt = $this->pdo->query("SELECT setting_key, setting_value, value_type, updated_at FROM chat_settings ORDER BY setting_key");
        $settings = [];
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $key = (string)$row['setting_key'];
            $settings[$key] = $this->castValue($row['setting_value'], $row['value_type']);
            if (!$withSecret && $key === 'chat.web_search_api_key') {
                $settings[$key] = self::maskSecret((string)$settings[$key]);
            }
        }
        return $settings;
    }

    public function getProvider(bool $withSecret = false, ?int $id = null): ?array {
        $this->ensureProviderSeeded();
        if ($id !== null) {
            $stmt = $this->pdo->prepare($this->providerSelectSql('WHERE p.id = :id LIMIT 1'));
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $row = $this->pdo->query($this->providerSelectSql('WHERE p.is_default = 1 ORDER BY p.id LIMIT 1'))->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $row = $this->pdo->query($this->providerSelectSql('ORDER BY p.frontend_sort_order, p.id LIMIT 1'))->fetch(PDO::FETCH_ASSOC);
            }
        }
        if (!$row) {
            return null;
        }
        return $this->hydrateProvider($row, $withSecret);
    }

    public function getDefaultProvider(bool $withSecret = false): ?array {
        return $this->getProvider($withSecret, null);
    }

    public function listProviders(bool $withSecret = false): array {
        $this->ensureProviderSeeded();
        $rows = $this->pdo->query($this->providerSelectSql('ORDER BY p.frontend_sort_order, p.id'))->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(function ($row) use ($withSecret) {
            return $this->hydrateProvider($row, $withSecret);
        }, $rows);
    }

    public function getRuntimeProvider(?int $id = null, ?int $userId = null): ?array {
        if ($id !== null) {
            $provider = $this->getProvider(true, $id);
            return $this->isRuntimeUsable($provider, $userId) ? $provider : null;
        }

        $provider = $this->getProvider(true, null);
        if ($this->isRuntimeUsable($provider, $userId)) {
            return $provider;
        }

        foreach ($this->listProviders(true) as $candidate) {
            if ($this->isRuntimeUsable($candidate, $userId)) {
                return $candidate;
            }
        }
        return null;
    }

    public function findProviderOption(int $id): ?array {
        $provider = $this->getProvider(true, $id);
        if (!$provider) {
            return null;
        }
        return [
            'id' => (int)$provider['id'],
            'vendor_id' => (int)($provider['vendor_id'] ?? 0),
            'model' => (string)($provider['model'] ?? ''),
            'endpoint_path' => (string)($provider['endpoint_path'] ?? ChatProviderEndpointResolver::DEFAULT_ENDPOINT),
            'reasoning_effort' => (string)($provider['reasoning_effort'] ?? ''),
            'extra_params' => $provider['extra_params'] ?? [],
            'is_active' => (int)($provider['is_active'] ?? 0) === 1,
            'is_visible' => (int)($provider['is_visible'] ?? 0) === 1,
            'is_runtime_usable' => $this->isRuntimeUsable($provider, null),
        ];
    }

    public function listVendors(bool $withSecret = false): array {
        $this->ensureProviderSeeded();
        $rows = $this->pdo->query("SELECT * FROM chat_ai_vendor ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(function ($row) use ($withSecret) {
            return $this->hydrateVendor($row, $withSecret);
        }, $rows);
    }

    public function getVendor(int $id, bool $withSecret = false): ?array {
        $this->ensureProviderSchema();
        $stmt = $this->pdo->prepare("SELECT * FROM chat_ai_vendor WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrateVendor($row, $withSecret) : null;
    }

    public function saveVendor(array $input, ?int $updatedBy = null): array {
        $this->ensureProviderSchema();
        $id = isset($input['id']) && $input['id'] !== '' && $input['id'] !== null ? (int)$input['id'] : null;
        $name = trim((string)($input['name'] ?? ''));
        $providerType = trim((string)($input['provider_type'] ?? 'openai_compatible'));
        $baseUrl = $this->normalizeProviderBaseUrl((string)($input['base_url'] ?? ''));
        $apiKey = trim((string)($input['api_key'] ?? ''));
        $isActive = !empty($input['is_active']) ? 1 : 0;
        $isVisible = array_key_exists('is_visible', $input) ? (!empty($input['is_visible']) ? 1 : 0) : 1;
        $sortOrder = isset($input['sort_order']) ? (int)$input['sort_order'] : null;

        if ($id !== null && $this->getVendor($id, true) === null) {
            throw new InvalidArgumentException('厂商不存在');
        }
        if ($name === '') {
            $name = $this->vendorNameFromUrl($baseUrl);
        }
        if ($name === '') {
            throw new InvalidArgumentException('厂商名称不能为空');
        }
        if ($baseUrl === '') {
            throw new InvalidArgumentException('厂商接口地址不能为空');
        }

        if ($id !== null && $apiKey === '') {
            $current = $this->getVendor($id, true);
            if ($current && !empty($current['api_key'])) {
                $apiKey = (string)$current['api_key'];
            }
        }

        $now = app_now();
        if ($id === null) {
            if ($sortOrder === null) {
                $sortOrder = (int)$this->pdo->query("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM chat_ai_vendor")->fetchColumn();
            }
            $stmt = $this->pdo->prepare("INSERT INTO chat_ai_vendor
                (name, provider_type, base_url, api_key, is_active, is_visible, sort_order, updated_by, created_at, updated_at)
                VALUES (:name, :provider_type, :base_url, :api_key, :is_active, :is_visible, :sort_order, :updated_by, :created_at, :updated_at)");
            $stmt->execute([
                ':name' => $name,
                ':provider_type' => $providerType,
                ':base_url' => $baseUrl,
                ':api_key' => $apiKey,
                ':is_active' => $isActive,
                ':is_visible' => $isVisible,
                ':sort_order' => (int)$sortOrder,
                ':updated_by' => $updatedBy,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $id = (int)$this->pdo->lastInsertId();
        } else {
            $stmt = $this->pdo->prepare("UPDATE chat_ai_vendor SET
                name = :name,
                provider_type = :provider_type,
                base_url = :base_url,
                api_key = :api_key,
                is_active = :is_active,
                is_visible = :is_visible,
                sort_order = COALESCE(:sort_order, sort_order),
                updated_by = :updated_by,
                updated_at = :updated_at
                WHERE id = :id");
            $stmt->execute([
                ':id' => $id,
                ':name' => $name,
                ':provider_type' => $providerType,
                ':base_url' => $baseUrl,
                ':api_key' => $apiKey,
                ':is_active' => $isActive,
                ':is_visible' => $isVisible,
                ':sort_order' => $sortOrder,
                ':updated_by' => $updatedBy,
                ':updated_at' => $now,
            ]);
        }

        // Keep compatibility columns on model rows in sync for code paths or old scripts
        // that still inspect chat_ai_provider directly.
        $sync = $this->pdo->prepare("UPDATE chat_ai_provider
            SET provider_type = :provider_type, base_url = :base_url, api_key = :api_key, updated_at = :updated_at
            WHERE vendor_id = :vendor_id");
        $sync->execute([
            ':vendor_id' => $id,
            ':provider_type' => $providerType,
            ':base_url' => $baseUrl,
            ':api_key' => $apiKey,
            ':updated_at' => $now,
        ]);

        return $this->getVendor($id, false) ?: [];
    }

    public function deleteVendor(int $id): void {
        $this->ensureProviderSchema();
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM chat_ai_provider WHERE vendor_id = :id");
        $stmt->execute([':id' => $id]);
        if ((int)$stmt->fetchColumn() > 0) {
            throw new InvalidArgumentException('该厂商下还有模型，请先删除或迁移模型');
        }
        $del = $this->pdo->prepare("DELETE FROM chat_ai_vendor WHERE id = :id");
        $del->execute([':id' => $id]);
    }

    public function listVisibilityRules(int $userId): array {
        $this->ensureProviderSchema();
        if ($userId <= 0) {
            return [];
        }
        $stmt = $this->pdo->prepare("SELECT * FROM chat_user_model_visibility WHERE user_id = :user_id ORDER BY scope_type, scope_id, visibility");
        $stmt->execute([':user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function listVisibilitySummary(?int $userId = null): array {
        $this->ensureProviderSchema();
        $rows = $this->pdo->query("SELECT scope_type, scope_id, visibility, user_id FROM chat_user_model_visibility ORDER BY scope_type, scope_id, visibility, user_id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $summary = [];
        foreach ($rows as $row) {
            $scopeType = (string)($row['scope_type'] ?? '');
            $scopeId = (int)($row['scope_id'] ?? 0);
            $visibility = (string)($row['visibility'] ?? '');
            if (!in_array($scopeType, ['vendor', 'model'], true) || $scopeId <= 0 || !in_array($visibility, ['allow', 'deny'], true)) {
                continue;
            }
            if (!isset($summary[$scopeType])) {
                $summary[$scopeType] = [];
            }
            if (!isset($summary[$scopeType][$scopeId])) {
                $summary[$scopeType][$scopeId] = [
                    'allow_count' => 0,
                    'deny_count' => 0,
                    'current_user_allowed' => false,
                    'current_user_denied' => false,
                    'allow_user_ids' => [],
                ];
            }
            $rowUserId = (int)($row['user_id'] ?? 0);
            if ($visibility === 'allow') {
                $summary[$scopeType][$scopeId]['allow_count']++;
                $summary[$scopeType][$scopeId]['allow_user_ids'][] = $rowUserId;
                if ($userId !== null && $rowUserId === $userId) {
                    $summary[$scopeType][$scopeId]['current_user_allowed'] = true;
                }
            } elseif ($visibility === 'deny') {
                $summary[$scopeType][$scopeId]['deny_count']++;
                if ($userId !== null && $rowUserId === $userId) {
                    $summary[$scopeType][$scopeId]['current_user_denied'] = true;
                }
            }
        }
        return $summary;
    }

    public function listAllowlist(string $scopeType, int $scopeId): array {
        $scopeType = $this->normalizeVisibilityScope($scopeType);
        $this->assertVisibilityScope($scopeType, $scopeId);
        $stmt = $this->pdo->prepare("SELECT user_id FROM chat_user_model_visibility
            WHERE scope_type = :scope_type AND scope_id = :scope_id AND visibility = 'allow'
            ORDER BY user_id");
        $stmt->execute([':scope_type' => $scopeType, ':scope_id' => $scopeId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function setVisibilityRule(int $userId, string $scopeType, int $scopeId, bool $hidden): array {
        $scopeType = $this->normalizeVisibilityScope($scopeType);
        $this->assertVisibilityUserAndScope($userId, $scopeType, $scopeId);

        if ($hidden) {
            $stmt = $this->pdo->prepare("INSERT INTO chat_user_model_visibility
                (user_id, scope_type, scope_id, visibility, created_at, updated_at)
                VALUES (:user_id, :scope_type, :scope_id, 'deny', :created_at, :updated_at)
                ON CONFLICT(user_id, scope_type, scope_id, visibility) DO UPDATE SET updated_at = :updated_at2");
            $now = app_now();
            $stmt->execute([
                ':user_id' => $userId,
                ':scope_type' => $scopeType,
                ':scope_id' => $scopeId,
                ':created_at' => $now,
                ':updated_at' => $now,
                ':updated_at2' => $now,
            ]);
        } else {
            $stmt = $this->pdo->prepare("DELETE FROM chat_user_model_visibility WHERE user_id = :user_id AND scope_type = :scope_type AND scope_id = :scope_id AND visibility = 'deny'");
            $stmt->execute([
                ':user_id' => $userId,
                ':scope_type' => $scopeType,
                ':scope_id' => $scopeId,
            ]);
        }

        return $this->listVisibilityRules($userId);
    }

    public function setAllowRule(int $userId, string $scopeType, int $scopeId, bool $allowed): array {
        $scopeType = $this->normalizeVisibilityScope($scopeType);
        $this->assertVisibilityUserAndScope($userId, $scopeType, $scopeId);

        if ($allowed) {
            $now = app_now();
            $clearDeny = $this->pdo->prepare("DELETE FROM chat_user_model_visibility WHERE user_id = :user_id AND scope_type = :scope_type AND scope_id = :scope_id AND visibility = 'deny'");
            $clearDeny->execute([
                ':user_id' => $userId,
                ':scope_type' => $scopeType,
                ':scope_id' => $scopeId,
            ]);
            $stmt = $this->pdo->prepare("INSERT INTO chat_user_model_visibility
                (user_id, scope_type, scope_id, visibility, created_at, updated_at)
                VALUES (:user_id, :scope_type, :scope_id, 'allow', :created_at, :updated_at)
                ON CONFLICT(user_id, scope_type, scope_id, visibility) DO UPDATE SET updated_at = :updated_at2");
            $stmt->execute([
                ':user_id' => $userId,
                ':scope_type' => $scopeType,
                ':scope_id' => $scopeId,
                ':created_at' => $now,
                ':updated_at' => $now,
                ':updated_at2' => $now,
            ]);
        } else {
            $stmt = $this->pdo->prepare("DELETE FROM chat_user_model_visibility WHERE user_id = :user_id AND scope_type = :scope_type AND scope_id = :scope_id AND visibility = 'allow'");
            $stmt->execute([
                ':user_id' => $userId,
                ':scope_type' => $scopeType,
                ':scope_id' => $scopeId,
            ]);
        }

        return $this->listVisibilityRules($userId);
    }

    public function replaceAllowlist(string $scopeType, int $scopeId, array $userIds): array {
        $scopeType = $this->normalizeVisibilityScope($scopeType);
        $this->assertVisibilityScope($scopeType, $scopeId);
        $cleanUserIds = [];
        foreach ($userIds as $userId) {
            $userId = (int)$userId;
            if ($userId > 0) {
                $cleanUserIds[$userId] = true;
            }
        }
        $cleanUserIds = array_keys($cleanUserIds);
        sort($cleanUserIds);

        $this->pdo->beginTransaction();
        try {
            $delete = $this->pdo->prepare("DELETE FROM chat_user_model_visibility WHERE scope_type = :scope_type AND scope_id = :scope_id AND visibility = 'allow'");
            $delete->execute([':scope_type' => $scopeType, ':scope_id' => $scopeId]);
            $insert = $this->pdo->prepare("INSERT INTO chat_user_model_visibility
                (user_id, scope_type, scope_id, visibility, created_at, updated_at)
                VALUES (:user_id, :scope_type, :scope_id, 'allow', :created_at, :updated_at)");
            $now = app_now();
            foreach ($cleanUserIds as $userId) {
                $insert->execute([
                    ':user_id' => $userId,
                    ':scope_type' => $scopeType,
                    ':scope_id' => $scopeId,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $this->listAllowlist($scopeType, $scopeId);
    }

    public function isProviderVisibleToUser(int $providerId, int $userId): bool {
        $provider = $this->getProvider(false, $providerId);
        return $provider !== null
            && (int)($provider['is_active'] ?? 0) === 1
            && (int)($provider['is_visible'] ?? 0) === 1
            && $this->isProviderVisibleByUserRules($provider, $userId);
    }

    private function hydrateVendor(array $row, bool $withSecret): array {
        $row['id'] = (int)($row['id'] ?? 0);
        $row['is_active'] = (int)($row['is_active'] ?? 0) === 1 ? 1 : 0;
        $row['is_visible'] = (int)($row['is_visible'] ?? 1) === 1 ? 1 : 0;
        $row['sort_order'] = (int)($row['sort_order'] ?? 0);
        $row['name'] = (string)($row['name'] ?? '');
        $row['provider_type'] = (string)($row['provider_type'] ?? 'openai_compatible');
        $row['base_url'] = (string)($row['base_url'] ?? '');
        if (!$withSecret) {
            $row['api_key_masked'] = self::maskSecret((string)($row['api_key'] ?? ''));
            unset($row['api_key']);
        }
        return $row;
    }

    private function hydrateProvider(array $row, bool $withSecret): array {
        $vendorId = (int)($row['vendor_id'] ?? 0);
        $vendor = [
            'id' => $vendorId,
            'name' => (string)($row['vendor_name'] ?? ''),
            'provider_type' => (string)($row['vendor_provider_type'] ?? ''),
            'base_url' => (string)($row['vendor_base_url'] ?? ''),
            'is_active' => (int)($row['vendor_is_active'] ?? 1) === 1 ? 1 : 0,
            'is_visible' => (int)($row['vendor_is_visible'] ?? 1) === 1 ? 1 : 0,
            'sort_order' => (int)($row['vendor_sort_order'] ?? 0),
        ];

        $row['vendor_id'] = $vendorId;
        $row['vendor_name'] = $vendor['name'];
        $row['vendor'] = $vendor;
        $row['base_url_configured'] = (string)($row['base_url'] ?? '');
        $row['model_is_active'] = (int)($row['is_active'] ?? 0) === 1 ? 1 : 0;
        $row['model_is_visible'] = (int)($row['is_visible'] ?? 1) === 1 ? 1 : 0;
        $row['provider_type'] = $vendorId > 0 && $vendor['provider_type'] !== '' ? $vendor['provider_type'] : (string)($row['provider_type'] ?? 'openai_compatible');
        $row['vendor_base_url'] = $vendorId > 0 && $vendor['base_url'] !== '' ? $vendor['base_url'] : (string)($row['base_url'] ?? '');
        if ($row['vendor_base_url'] === '' && $row['base_url_configured'] !== '') {
            $row['vendor_base_url'] = ChatProviderEndpointResolver::stripKnownEndpoint((string)$row['base_url_configured']);
        }
        $row['endpoint_path'] = $this->normalizeProviderEndpointPath((string)($row['endpoint_path'] ?? ''));
        $row['endpoint_url'] = ChatProviderEndpointResolver::join((string)$row['vendor_base_url'], (string)$row['endpoint_path']);
        $row['base_url'] = $row['endpoint_url'];
        $effectiveApiKey = $vendorId > 0 && array_key_exists('vendor_api_key', $row) && (string)$row['vendor_api_key'] !== ''
            ? (string)$row['vendor_api_key']
            : (string)($row['api_key'] ?? '');
        $row['api_key'] = $effectiveApiKey;
        $row['is_default'] = (int)($row['is_default'] ?? 0) === 1 ? 1 : 0;
        $row['is_active'] = ($row['model_is_active'] === 1 && $vendor['is_active'] === 1) ? 1 : 0;
        $row['is_visible'] = ($row['model_is_visible'] === 1 && $vendor['is_visible'] === 1) ? 1 : 0;
        $row['sort_order'] = (int)($row['sort_order'] ?? 0);
        $row['frontend_sort_order'] = (int)($row['frontend_sort_order'] ?? 0);
        $row['context_window'] = (int)($row['context_window'] ?? 0);
        $row['max_output_tokens'] = (int)($row['max_output_tokens'] ?? 0);
        $row['icon'] = (string)($row['icon'] ?? '');
        $row['description'] = (string)($row['description'] ?? '');
        $row['extra_params'] = $this->decodeJsonObject((string)($row['extra_params'] ?? '{}'));
        $row['extra_headers'] = $this->decodeJsonObject((string)($row['extra_headers'] ?? '{}'));
        $row['capabilities'] = ChatModelPresets::normalize($row['capabilities'] ?? null);
        unset($row['capabilities']['output']['image_api']);
        if ($row['context_window'] > 0) {
            $row['capabilities']['limits']['context_window'] = $row['context_window'];
        }
        if ($row['max_output_tokens'] > 0) {
            $row['capabilities']['limits']['max_output_tokens'] = $row['max_output_tokens'];
        }
        unset(
            $row['vendor_api_key'],
            $row['vendor_provider_type'],
            $row['vendor_is_active'],
            $row['vendor_is_visible'],
            $row['vendor_sort_order']
        );
        if (!$withSecret) {
            $row['api_key_masked'] = self::maskSecret($effectiveApiKey);
            unset($row['api_key']);
        }
        return $row;
    }

    public function saveSettings(array $settings, ?int $updatedBy = null): array {
        $allowed = [
            'chat.enabled' => 'boolean',
            'chat.entry_visible' => 'boolean',
            'chat.daily_user_limit' => 'integer',
            'chat.recent_context_limit' => 'integer',
            'chat.summary_enabled' => 'boolean',
            'chat.summary_trigger_messages' => 'integer',
            'chat.summary_trigger_tokens' => 'integer',
            'chat.summary_chunk_context_limit' => 'integer',
            'chat.memory_enabled' => 'boolean',
            'chat.memory_v2_enabled' => 'boolean',
            'chat.memory_v2_read_enabled' => 'boolean',
            'chat.memory_v2_write_enabled' => 'boolean',
            'chat.memory_v2_review_threshold' => 'float',
            'chat.memory_v2_auto_apply_threshold' => 'float',
            'chat.memory_v2_cleanup_max_rounds' => 'integer',
            'chat.memory_v2_cleanup_strong_threshold' => 'float',
            'chat.memory_v2_cleanup_medium_threshold' => 'float',
            'chat.memory_v2_cleanup_cluster_limit' => 'integer',
            'chat.memory_limit' => 'integer',
            'chat.title_provider_id' => 'integer',
            'chat.memory_provider_id' => 'integer',
            'chat.memory_extractor_max_chars' => 'integer',
            'chat.embedding_provider_id' => 'integer',
            'chat.embedding_top_k' => 'integer',
            'chat.auto_memory_enabled' => 'boolean',
            'chat.auto_memory_min_new_messages' => 'integer',
            'chat.auto_memory_max_items_per_run' => 'integer',
            'chat.auto_memory_quiet_seconds' => 'integer',
            'chat.tools_enabled' => 'boolean',
            'chat.tools_max_rounds' => 'integer',
            'chat.tool_planner_enabled' => 'boolean',
            'chat.tool_planner_max_calls' => 'integer',
            'chat.agent_enabled' => 'boolean',
            'chat.agent_max_tool_calls' => 'integer',
            'chat.agent_total_timeout_seconds' => 'integer',
            'chat.agent_duplicate_call_limit' => 'integer',
            'chat.agent_retry_count' => 'integer',
            'chat.agent_tool_context_chars' => 'integer',
            'chat.agent_single_tool_timeout_seconds' => 'integer',
            'chat.image_tool_enabled' => 'boolean',
            'chat.image_tool_analyze_provider_id' => 'integer',
            'chat.image_tool_generate_provider_id' => 'integer',
            'chat.image_tool_edit_provider_id' => 'integer',
            'chat.image_tool_edit_provider_mode' => 'string',
            'chat.image_tool_default_size' => 'string',
            'chat.image_tool_default_quality' => 'string',
            'chat.image_tool_max_count' => 'integer',
            'chat.image_tool_timeout_seconds' => 'integer',
            'chat.http_tool_block_private_ips' => 'boolean',
            'chat.http_tool_port_allowlist' => 'string',
            'chat.http_tool_timeout_seconds' => 'integer',
            'chat.http_tool_max_response_bytes' => 'integer',
            'chat.http_tool_allow_redirects' => 'boolean',
            'chat.http_tool_max_redirects' => 'integer',
            'chat.web_search_provider' => 'string',
            'chat.web_search_api_key' => 'string',
            'chat.web_search_endpoint' => 'string',
            'chat.web_search_count' => 'integer',
            'chat.web_search_timeout' => 'integer',
            'chat.web_search_adapter' => 'string',
        ];
        $stmt = $this->pdo->prepare("INSERT INTO chat_settings (setting_key, setting_value, value_type, updated_by, updated_at)
            VALUES (:key, :value, :type, :updated_by, :updated_at)
            ON CONFLICT(setting_key) DO UPDATE SET setting_value = :value2, value_type = :type2, updated_by = :updated_by2, updated_at = :updated_at2");
        $now = app_now();
        foreach ($allowed as $key => $type) {
            if (!array_key_exists($key, $settings)) {
                continue;
            }
            if ($key === 'chat.web_search_api_key' && trim((string)$settings[$key]) === '') {
                continue;
            }
            $value = $this->normalizeSettingValue($settings[$key], $type);
            $stmt->execute([
                ':key' => $key,
                ':value' => $value,
                ':type' => $type,
                ':updated_by' => $updatedBy,
                ':updated_at' => $now,
                ':value2' => $value,
                ':type2' => $type,
                ':updated_by2' => $updatedBy,
                ':updated_at2' => $now,
            ]);
        }
        return $this->getAll(false);
    }

    public function saveProvider(array $input, ?int $updatedBy = null): array {
        $this->ensureProviderSchema();
        $id = isset($input['id']) && $input['id'] !== '' && $input['id'] !== null ? (int)$input['id'] : null;
        $current = $id !== null ? $this->getProvider(true, $id) : null;
        if ($id !== null && $current === null) {
            throw new InvalidArgumentException('模型不存在');
        }
        $vendorId = isset($input['vendor_id']) ? (int)$input['vendor_id'] : (int)($current['vendor_id'] ?? 0);

        if ($vendorId <= 0) {
            $vendorId = $this->findOrCreateVendorFromProviderInput($input, $updatedBy);
        }
        $vendor = $this->getVendor($vendorId, true);
        if ($vendor === null) {
            throw new InvalidArgumentException('请选择有效厂商');
        }

        $name = trim((string)($input['name'] ?? ($current['name'] ?? '聊天模型')));
        $model = trim((string)($input['model'] ?? ''));
        $endpointPath = $this->normalizeProviderEndpointPath((string)($input['endpoint_path'] ?? ($current['endpoint_path'] ?? ChatProviderEndpointResolver::DEFAULT_ENDPOINT)));
        $reasoningEffort = trim((string)($input['reasoning_effort'] ?? ''));
        $isActive = !empty($input['is_active']) ? 1 : 0;
        $isDefault = !empty($input['is_default']) ? 1 : 0;
        $isVisible = array_key_exists('is_visible', $input) ? (!empty($input['is_visible']) ? 1 : 0) : 1;
        $sortOrder = isset($input['sort_order']) ? (int)$input['sort_order'] : null;
        $extraParams = $this->normalizeJsonInput($input['extra_params'] ?? '{}');
        $extraHeaders = $this->normalizeJsonInput($input['extra_headers'] ?? '{}');
        $contextWindow = isset($input['context_window']) ? max(0, (int)$input['context_window']) : 0;
        $maxOutputTokens = isset($input['max_output_tokens']) ? max(0, (int)$input['max_output_tokens']) : 0;
        $icon = trim((string)($input['icon'] ?? ''));
        $description = trim((string)($input['description'] ?? ''));
        $capabilities = $this->normalizeCapabilitiesInput($input['capabilities'] ?? null, $model, $contextWindow, $maxOutputTokens);

        if ($name === '') {
            throw new InvalidArgumentException('模型显示名不能为空');
        }
        if ($model === '') {
            throw new InvalidArgumentException('模型 ID 不能为空');
        }

        $providerType = (string)$vendor['provider_type'];
        $baseUrl = (string)$vendor['base_url'];
        $apiKey = (string)($vendor['api_key'] ?? '');

        $now = app_now();
        $this->pdo->beginTransaction();
        try {
            if ($id === null) {
                if ($sortOrder === null) {
                    $orderStmt = $this->pdo->prepare("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM chat_ai_provider WHERE vendor_id = :vendor_id");
                    $orderStmt->execute([':vendor_id' => $vendorId]);
                    $sortOrder = (int)$orderStmt->fetchColumn();
                }
                $frontendSortOrder = (int)$this->pdo->query("SELECT COALESCE(MAX(frontend_sort_order), -1) + 1 FROM chat_ai_provider")->fetchColumn();
                $stmt = $this->pdo->prepare("INSERT INTO chat_ai_provider
                    (vendor_id, name, provider_type, base_url, endpoint_path, api_key, model, extra_params, extra_headers, reasoning_effort, is_active, is_default, is_visible, sort_order, frontend_sort_order, capabilities, context_window, max_output_tokens, icon, description, updated_by, created_at, updated_at)
                    VALUES (:vendor_id, :name, :provider_type, :base_url, :endpoint_path, :api_key, :model, :extra_params, :extra_headers, :reasoning_effort, :is_active, :is_default, :is_visible, :sort_order, :frontend_sort_order, :capabilities, :context_window, :max_output_tokens, :icon, :description, :updated_by, :created_at, :updated_at)");
                $stmt->execute([
                    ':vendor_id' => $vendorId,
                    ':name' => $name,
                    ':provider_type' => $providerType,
                    ':base_url' => $baseUrl,
                    ':endpoint_path' => $endpointPath,
                    ':api_key' => $apiKey,
                    ':model' => $model,
                    ':extra_params' => $extraParams,
                    ':extra_headers' => $extraHeaders,
                    ':reasoning_effort' => $reasoningEffort,
                    ':is_active' => $isActive,
                    ':is_default' => $isDefault,
                    ':is_visible' => $isVisible,
                    ':sort_order' => (int)$sortOrder,
                    ':frontend_sort_order' => $frontendSortOrder,
                    ':capabilities' => $capabilities,
                    ':context_window' => $contextWindow,
                    ':max_output_tokens' => $maxOutputTokens,
                    ':icon' => $icon,
                    ':description' => $description,
                    ':updated_by' => $updatedBy,
                    ':created_at' => $now,
                    ':updated_at' => $now,
                ]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $stmt = $this->pdo->prepare("UPDATE chat_ai_provider SET
                    vendor_id = :vendor_id,
                    name = :name,
                    provider_type = :provider_type,
                    base_url = :base_url,
                    endpoint_path = :endpoint_path,
                    api_key = :api_key,
                    model = :model,
                    extra_params = :extra_params,
                    extra_headers = :extra_headers,
                    reasoning_effort = :reasoning_effort,
                    is_active = :is_active,
                    is_default = :is_default,
                    is_visible = :is_visible,
                    sort_order = COALESCE(:sort_order, sort_order),
                    capabilities = :capabilities,
                    context_window = :context_window,
                    max_output_tokens = :max_output_tokens,
                    icon = :icon,
                    description = :description,
                    updated_by = :updated_by,
                    updated_at = :updated_at
                    WHERE id = :id");
                $stmt->execute([
                    ':id' => $id,
                    ':vendor_id' => $vendorId,
                    ':name' => $name,
                    ':provider_type' => $providerType,
                    ':base_url' => $baseUrl,
                    ':endpoint_path' => $endpointPath,
                    ':api_key' => $apiKey,
                    ':model' => $model,
                    ':extra_params' => $extraParams,
                    ':extra_headers' => $extraHeaders,
                    ':reasoning_effort' => $reasoningEffort,
                    ':is_active' => $isActive,
                    ':is_default' => $isDefault,
                    ':is_visible' => $isVisible,
                    ':sort_order' => $sortOrder,
                    ':capabilities' => $capabilities,
                    ':context_window' => $contextWindow,
                    ':max_output_tokens' => $maxOutputTokens,
                    ':icon' => $icon,
                    ':description' => $description,
                    ':updated_by' => $updatedBy,
                    ':updated_at' => $now,
                ]);
            }

            if ($isDefault === 1) {
                $cleanup = $this->pdo->prepare("UPDATE chat_ai_provider SET is_default = 0 WHERE id <> :id");
                $cleanup->execute([':id' => $id]);
            } else {
                $remaining = (int)$this->pdo->query("SELECT COUNT(*) FROM chat_ai_provider WHERE is_default = 1")->fetchColumn();
                if ($remaining === 0) {
                    $promote = $this->pdo->prepare("UPDATE chat_ai_provider SET is_default = 1 WHERE id = :id");
                    $promote->execute([':id' => $id]);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $this->getProvider(false, $id) ?: [];
    }

    public function setDefaultProvider(int $id, ?int $updatedBy = null): array {
        $now = app_now();
        $this->pdo->beginTransaction();
        try {
            $check = $this->pdo->prepare($this->providerSelectSql('WHERE p.id = :id LIMIT 1'));
            $check->execute([':id' => $id]);
            $row = $check->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new InvalidArgumentException('模型不存在');
            }
            $provider = $this->hydrateProvider($row, true);
            if ((int)($provider['is_active'] ?? 0) !== 1 || trim((string)($provider['api_key'] ?? '')) === '' || trim(ChatProviderEndpointResolver::resolveUrl($provider)) === '' || trim((string)($provider['model'] ?? '')) === '') {
                throw new InvalidArgumentException('默认模型必须启用且连接配置完整');
            }
            $clear = $this->pdo->prepare("UPDATE chat_ai_provider SET is_default = 0, updated_by = :updated_by, updated_at = :updated_at WHERE is_default = 1");
            $clear->execute([':updated_by' => $updatedBy, ':updated_at' => $now]);
            $set = $this->pdo->prepare("UPDATE chat_ai_provider SET is_default = 1, updated_by = :updated_by, updated_at = :updated_at WHERE id = :id");
            $set->execute([':id' => $id, ':updated_by' => $updatedBy, ':updated_at' => $now]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $this->getProvider(false, $id) ?: [];
    }

    public function moveProvider(int $id, string $direction): array {
        $direction = $direction === 'up' ? 'up' : 'down';
        $this->pdo->beginTransaction();
        try {
            $target = $this->getProvider(true, $id);
            if (!$target) {
                throw new InvalidArgumentException('模型不存在');
            }
            $vendorId = (int)($target['vendor_id'] ?? 0);
            $stmt = $this->pdo->prepare("SELECT id FROM chat_ai_provider WHERE vendor_id = :vendor_id ORDER BY sort_order, id");
            $stmt->execute([':vendor_id' => $vendorId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $update = $this->pdo->prepare("UPDATE chat_ai_provider SET sort_order = :so WHERE id = :id");
            $myOrder = null;
            foreach ($rows as $i => $row) {
                $update->execute([':so' => $i, ':id' => (int)$row['id']]);
                if ((int)$row['id'] === $id) {
                    $myOrder = $i;
                }
            }
            if ($myOrder === null) {
                throw new InvalidArgumentException('模型不存在');
            }
            $neighborOrder = $direction === 'up' ? $myOrder - 1 : $myOrder + 1;
            if ($neighborOrder < 0 || $neighborOrder >= count($rows)) {
                $this->pdo->commit();
                return $this->listProviders(false);
            }
            $neighborId = (int)$rows[$neighborOrder]['id'];
            $update->execute([':so' => $neighborOrder, ':id' => $id]);
            $update->execute([':so' => $myOrder, ':id' => $neighborId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $this->listProviders(false);
    }

    public function moveProviderFrontend(int $id, string $direction): array {
        $direction = $direction === 'up' ? 'up' : 'down';
        $this->ensureProviderSchema();
        $this->pdo->beginTransaction();
        try {
            $target = $this->getProvider(true, $id);
            if (!$target) {
                throw new InvalidArgumentException('Provider not found');
            }
            $rows = $this->pdo->query("SELECT id FROM chat_ai_provider ORDER BY frontend_sort_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $update = $this->pdo->prepare("UPDATE chat_ai_provider SET frontend_sort_order = :sort_order WHERE id = :id");
            $myOrder = null;
            foreach ($rows as $idx => $row) {
                $rowId = (int)$row['id'];
                $update->execute([':sort_order' => $idx, ':id' => $rowId]);
                if ($rowId === $id) {
                    $myOrder = $idx;
                }
            }
            if ($myOrder === null) {
                throw new InvalidArgumentException('Provider not found');
            }
            $neighborOrder = $direction === 'up' ? $myOrder - 1 : $myOrder + 1;
            if ($neighborOrder < 0 || $neighborOrder >= count($rows)) {
                $this->pdo->commit();
                return $this->listProviders(false);
            }
            $neighborId = (int)$rows[$neighborOrder]['id'];
            $update->execute([':sort_order' => $neighborOrder, ':id' => $id]);
            $update->execute([':sort_order' => $myOrder, ':id' => $neighborId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $this->listProviders(false);
    }

    public function swapProviderFrontend(int $id, int $targetId): array {
        if ($id === $targetId) {
            return $this->listProviders(false);
        }
        $this->ensureProviderSchema();
        $this->pdo->beginTransaction();
        try {
            $rows = $this->pdo->query("SELECT id FROM chat_ai_provider ORDER BY frontend_sort_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $update = $this->pdo->prepare("UPDATE chat_ai_provider SET frontend_sort_order = :sort_order WHERE id = :id");
            $orders = [];
            foreach ($rows as $idx => $row) {
                $rowId = (int)$row['id'];
                $update->execute([':sort_order' => $idx, ':id' => $rowId]);
                $orders[$rowId] = $idx;
            }
            if (!array_key_exists($id, $orders) || !array_key_exists($targetId, $orders)) {
                throw new InvalidArgumentException('Provider not found');
            }
            $update->execute([':sort_order' => $orders[$targetId], ':id' => $id]);
            $update->execute([':sort_order' => $orders[$id], ':id' => $targetId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $this->listProviders(false);
    }

    public function deleteProvider(int $id): void {
        $row = $this->pdo->prepare("SELECT is_default FROM chat_ai_provider WHERE id = :id");
        $row->execute([':id' => $id]);
        $current = $row->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            throw new InvalidArgumentException('模型不存在');
        }
        $count = (int)$this->pdo->query("SELECT COUNT(*) FROM chat_ai_provider")->fetchColumn();
        if ($count <= 1) {
            throw new InvalidArgumentException('至少需要保留一个模型');
        }
        $this->pdo->beginTransaction();
        try {
            $del = $this->pdo->prepare("DELETE FROM chat_ai_provider WHERE id = :id");
            $del->execute([':id' => $id]);
            $vis = $this->pdo->prepare("DELETE FROM chat_user_model_visibility WHERE scope_type = 'model' AND scope_id = :id");
            $vis->execute([':id' => $id]);
            if ((int)($current['is_default'] ?? 0) === 1) {
                $promote = $this->pdo->prepare("UPDATE chat_ai_provider SET is_default = 1 WHERE id = (SELECT id FROM chat_ai_provider ORDER BY frontend_sort_order, id LIMIT 1)");
                $promote->execute();
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function ensureProviderSeeded(): void {
        $this->ensureProviderSchema();
        $exists = (int)$this->pdo->query("SELECT COUNT(*) FROM chat_ai_provider")->fetchColumn();
        if ($exists > 0) {
            return;
        }

        try {
            $source = getActiveProvider();
            if (empty($source['api_key']) || empty($source['base_url']) || empty($source['model'])) {
                return;
            }
            $endpointPath = ChatProviderEndpointResolver::endpointFromLegacy((string)$source['base_url']);
            $vendor = $this->saveVendor([
                'name' => '默认厂商',
                'provider_type' => $source['provider_type'] ?? 'openai_compatible',
                'base_url' => $source['base_url'],
                'api_key' => $source['api_key'],
                'is_active' => 1,
                'is_visible' => 1,
            ]);
            $this->saveProvider([
                'vendor_id' => (int)$vendor['id'],
                'name' => '聊天模型',
                'model' => $source['model'],
                'endpoint_path' => $endpointPath,
                'extra_params' => json_encode($source['extra_params'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'extra_headers' => json_encode($source['extra_headers'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'reasoning_effort' => $source['reasoning_effort'] ?? '',
                'is_active' => 1,
                'is_default' => 1,
                'is_visible' => 1,
            ]);
        } catch (Throwable $e) {
        }
    }

    public function enforceDailyUserLimit(?int $userId): void {
        if ($userId === null) {
            return;
        }
        $settings = $this->getAll();
        $limit = (int)($settings['chat.daily_user_limit'] ?? 50);
        if ($limit <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(call_count), 0) FROM chat_usage_daily WHERE stat_date = :stat_date AND user_id = :user_id");
        $stmt->execute([':stat_date' => app_today(), ':user_id' => $userId]);
        $used = (int)$stmt->fetchColumn();
        if ($used >= $limit) {
            Response::error('CHAT_DAILY_LIMIT_EXCEEDED', '今日聊天次数已达上限，请明天再试', 429, [
                'limit' => $limit,
                'used' => $used,
            ]);
            exit;
        }
    }

    public function ensureChatEnabled(): void {
        $settings = $this->getAll();
        if (empty($settings['chat.enabled'])) {
            Response::error('CHAT_DISABLED', '聊天功能已关闭', 403);
            exit;
        }
    }

    public function getTitleRuntimeProvider(): ?array {
        return $this->getTitleRuntimeProviderForUser(null);
    }

    public function getTitleRuntimeProviderForUser(?int $userId = null): ?array {
        $settings = $this->getAll();
        $configured = (int)($settings['chat.title_provider_id'] ?? 0);
        if ($configured <= 0) {
            return null;
        }
        return $this->getRuntimeProvider($configured, $userId);
    }

    public function getMemoryRuntimeProvider(): ?array {
        return $this->getMemoryRuntimeProviderForUser(null);
    }

    public function getMemoryRuntimeProviderForUser(?int $userId = null): ?array {
        $settings = $this->getAll();
        $configured = (int)($settings['chat.memory_provider_id'] ?? 0);
        if ($configured > 0) {
            $provider = $this->getRuntimeProvider($configured, $userId);
            if ($provider !== null) {
                return $provider;
            }
        }
        return $this->getRuntimeProvider(null, $userId);
    }

    public function getEmbeddingRuntimeProvider(): ?array {
        return $this->getEmbeddingRuntimeProviderForUser(null);
    }

    public function getEmbeddingRuntimeProviderForUser(?int $userId = null): ?array {
        $settings = $this->getAll();
        $configured = (int)($settings['chat.embedding_provider_id'] ?? 0);
        if ($configured <= 0) {
            return null;
        }
        $provider = $this->getRuntimeProvider($configured, $userId);
        if ($provider === null) {
            return null;
        }
        $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
        if (empty($caps['features']['embedding'])) {
            return null;
        }
        return $provider;
    }

    public function getModelOptions(bool $onlyVisible = true, ?int $userId = null): array {
        $providers = $this->listProviders(false);
        $list = [];
        foreach ($providers as $provider) {
            if ($onlyVisible) {
                if ((int)($provider['is_visible'] ?? 0) !== 1 || (int)($provider['is_active'] ?? 0) !== 1) {
                    continue;
                }
                if ($userId !== null && !$this->isProviderVisibleByUserRules($provider, $userId)) {
                    continue;
                }
            }
            $effort = trim((string)($provider['reasoning_effort'] ?? ''));
            $modelId = trim((string)($provider['model'] ?? ''));
            $label = trim((string)($provider['name'] ?? '')) !== '' ? trim((string)$provider['name']) : $modelId;
            $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : ChatModelPresets::baseDefaults();
            unset($caps['output']['image_api']);
            $featuresReasoning = !empty($caps['features']['reasoning']);
            $list[] = [
                'id' => (int)$provider['id'],
                'vendor_id' => (int)($provider['vendor_id'] ?? 0),
                'vendor_name' => (string)($provider['vendor_name'] ?? ''),
                'label' => $label,
                'model' => $modelId,
                'endpoint_path' => (string)($provider['endpoint_path'] ?? ChatProviderEndpointResolver::DEFAULT_ENDPOINT),
                'icon' => (string)($provider['icon'] ?? ''),
                'description' => (string)($provider['description'] ?? ''),
                'reasoning' => $featuresReasoning || ($effort !== '' && strcasecmp($effort, 'none') !== 0),
                'reasoning_status_only' => !empty($caps['features']['reasoning_status_only']),
                'is_default' => (int)($provider['is_default'] ?? 0) === 1,
                'capabilities' => $caps,
                'context_window' => (int)($provider['context_window'] ?? 0),
                'max_output_tokens' => (int)($provider['max_output_tokens'] ?? 0),
            ];
        }
        return $list;
    }

    private function ensureDefaults(): void {
        $insert = $this->pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        foreach ([
            ['chat.enabled', 'true', 'boolean'],
            ['chat.entry_visible', 'true', 'boolean'],
            ['chat.daily_user_limit', '50', 'integer'],
            ['chat.recent_context_limit', '20', 'integer'],
            ['chat.summary_enabled', 'true', 'boolean'],
            ['chat.summary_trigger_messages', '30', 'integer'],
            ['chat.summary_trigger_tokens', '8000', 'integer'],
            ['chat.summary_chunk_context_limit', '3', 'integer'],
            ['chat.memory_enabled', 'true', 'boolean'],
            ['chat.memory_v2_enabled', 'false', 'boolean'],
            ['chat.memory_v2_read_enabled', 'false', 'boolean'],
            ['chat.memory_v2_write_enabled', 'false', 'boolean'],
            ['chat.memory_v2_review_threshold', '0.5', 'float'],
            ['chat.memory_v2_auto_apply_threshold', '0.88', 'float'],
            ['chat.memory_v2_cleanup_max_rounds', '3', 'integer'],
            ['chat.memory_v2_cleanup_strong_threshold', '0.92', 'float'],
            ['chat.memory_v2_cleanup_medium_threshold', '0.82', 'float'],
            ['chat.memory_v2_cleanup_cluster_limit', '8', 'integer'],
            ['chat.memory_limit', '20', 'integer'],
            ['chat.title_provider_id', '0', 'integer'],
            ['chat.memory_provider_id', '0', 'integer'],
            ['chat.memory_extractor_max_chars', '200000', 'integer'],
            ['chat.embedding_provider_id', '0', 'integer'],
            ['chat.embedding_top_k', '8', 'integer'],
            ['chat.auto_memory_enabled', 'true', 'boolean'],
            ['chat.auto_memory_min_new_messages', '6', 'integer'],
            ['chat.auto_memory_max_items_per_run', '5', 'integer'],
            ['chat.auto_memory_quiet_seconds', '0', 'integer'],
            ['chat.tools_enabled', 'true', 'boolean'],
            ['chat.tools_max_rounds', '1', 'integer'],
            ['chat.tool_planner_enabled', 'true', 'boolean'],
            ['chat.tool_planner_max_calls', '3', 'integer'],
            ['chat.agent_enabled', 'false', 'boolean'],
            ['chat.agent_max_tool_calls', '6', 'integer'],
            ['chat.agent_total_timeout_seconds', '90', 'integer'],
            ['chat.agent_duplicate_call_limit', '1', 'integer'],
            ['chat.agent_retry_count', '1', 'integer'],
            ['chat.agent_tool_context_chars', '2000', 'integer'],
            ['chat.agent_single_tool_timeout_seconds', '10', 'integer'],
            ['chat.image_tool_enabled', 'false', 'boolean'],
            ['chat.image_tool_analyze_provider_id', '0', 'integer'],
            ['chat.image_tool_generate_provider_id', '0', 'integer'],
            ['chat.image_tool_edit_provider_id', '0', 'integer'],
            ['chat.image_tool_edit_provider_mode', 'generate', 'string'],
            ['chat.image_tool_default_size', '1024x1024', 'string'],
            ['chat.image_tool_default_quality', 'standard', 'string'],
            ['chat.image_tool_max_count', '1', 'integer'],
            ['chat.image_tool_timeout_seconds', '120', 'integer'],
            ['chat.http_tool_block_private_ips', 'true', 'boolean'],
            ['chat.http_tool_port_allowlist', '80,443', 'string'],
            ['chat.http_tool_timeout_seconds', '10', 'integer'],
            ['chat.http_tool_max_response_bytes', '5242880', 'integer'],
            ['chat.http_tool_allow_redirects', 'false', 'boolean'],
            ['chat.http_tool_max_redirects', '0', 'integer'],
            ['chat.web_search_provider', '', 'string'],
            ['chat.web_search_api_key', '', 'string'],
            ['chat.web_search_endpoint', '', 'string'],
            ['chat.web_search_count', '5', 'integer'],
            ['chat.web_search_timeout', '20', 'integer'],
            ['chat.web_search_adapter', '{}', 'string'],
        ] as $setting) {
            $insert->execute([':key' => $setting[0], ':value' => $setting[1], ':type' => $setting[2]]);
        }
    }

    private function ensureProviderSchema(): void {
        if (self::$providerSchemaChecked) {
            return;
        }
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_ai_vendor (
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
        if (!$this->columnExists('chat_ai_provider', 'vendor_id')) {
            $this->pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN vendor_id INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_ai_provider', 'frontend_sort_order')) {
            $this->pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN frontend_sort_order INTEGER NOT NULL DEFAULT 0");
        }
        if (!$this->columnExists('chat_ai_provider', 'endpoint_path')) {
            $this->pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN endpoint_path TEXT NOT NULL DEFAULT '/v1/chat/completions'");
        }
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS chat_user_model_visibility (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            scope_type TEXT NOT NULL CHECK(scope_type IN ('vendor', 'model')),
            scope_id INTEGER NOT NULL,
            visibility TEXT NOT NULL DEFAULT 'deny' CHECK(visibility IN ('deny', 'allow')),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            UNIQUE(user_id, scope_type, scope_id, visibility)
        )");
        $this->ensureVisibilityRuleSchemaSupportsAllow();
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_vendor_sort ON chat_ai_vendor(sort_order, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_provider_vendor_sort ON chat_ai_provider(vendor_id, sort_order, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_ai_provider_frontend_sort ON chat_ai_provider(frontend_sort_order, id)');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_user_model_visibility_user ON chat_user_model_visibility(user_id, scope_type, scope_id)');
        $this->backfillProviderVendors();
        $this->backfillProviderFrontendSortOrder();
        $this->backfillProviderEndpointPaths();
        self::$providerSchemaChecked = true;
    }

    private function backfillProviderVendors(): void {
        $rows = $this->pdo->query("SELECT * FROM chat_ai_provider WHERE vendor_id = 0 OR vendor_id IS NULL ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (empty($rows)) {
            return;
        }
        $vendorByUrl = [];
        foreach ($this->pdo->query("SELECT id, base_url FROM chat_ai_vendor")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $vendor) {
            $vendorByUrl[$this->vendorKey((string)($vendor['base_url'] ?? ''))] = (int)$vendor['id'];
        }
        $insertVendor = $this->pdo->prepare("INSERT INTO chat_ai_vendor
            (name, provider_type, base_url, api_key, is_active, is_visible, sort_order, updated_by, created_at, updated_at)
            VALUES (:name, :provider_type, :base_url, :api_key, :is_active, :is_visible, :sort_order, :updated_by, :created_at, :updated_at)");
        $updateProvider = $this->pdo->prepare("UPDATE chat_ai_provider SET vendor_id = :vendor_id WHERE id = :id");
        foreach ($rows as $row) {
            $baseUrl = ChatProviderEndpointResolver::stripKnownEndpoint($this->normalizeProviderBaseUrl((string)($row['base_url'] ?? '')));
            $key = $this->vendorKey($baseUrl);
            if ($key === '') {
                $key = '__provider_' . (int)$row['id'];
            }
            if (!isset($vendorByUrl[$key])) {
                $now = app_now();
                $insertVendor->execute([
                    ':name' => $this->vendorNameFromUrl($baseUrl) ?: (string)($row['name'] ?? '默认厂商'),
                    ':provider_type' => (string)($row['provider_type'] ?? 'openai_compatible'),
                    ':base_url' => $baseUrl,
                    ':api_key' => (string)($row['api_key'] ?? ''),
                    ':is_active' => 1,
                    ':is_visible' => 1,
                    ':sort_order' => count($vendorByUrl),
                    ':updated_by' => $row['updated_by'] ?? null,
                    ':created_at' => (string)($row['created_at'] ?? $now),
                    ':updated_at' => (string)($row['updated_at'] ?? $now),
                ]);
                $vendorByUrl[$key] = (int)$this->pdo->lastInsertId();
            }
            $updateProvider->execute([':vendor_id' => $vendorByUrl[$key], ':id' => (int)$row['id']]);
        }
    }

    private function backfillProviderFrontendSortOrder(): void {
        if (!$this->columnExists('chat_ai_provider', 'frontend_sort_order')) {
            return;
        }
        $total = (int)$this->pdo->query("SELECT COUNT(*) FROM chat_ai_provider")->fetchColumn();
        $configured = (int)$this->pdo->query("SELECT COUNT(*) FROM chat_ai_provider WHERE frontend_sort_order <> 0")->fetchColumn();
        if ($total > 1 && $configured > 0) {
            return;
        }
        $rows = $this->pdo->query("
            SELECT p.id
            FROM chat_ai_provider p
            LEFT JOIN chat_ai_vendor v ON v.id = p.vendor_id
            ORDER BY COALESCE(v.sort_order, 999999), p.sort_order, p.id
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $update = $this->pdo->prepare("UPDATE chat_ai_provider SET frontend_sort_order = :sort_order WHERE id = :id");
        foreach ($rows as $idx => $row) {
            $update->execute([
                ':sort_order' => $idx,
                ':id' => (int)$row['id'],
            ]);
        }
    }

    private function backfillProviderEndpointPaths(): void {
        if (!$this->columnExists('chat_ai_provider', 'endpoint_path')) {
            return;
        }
        $rows = $this->pdo->query("SELECT p.id, p.base_url, p.endpoint_path, p.capabilities, v.base_url AS vendor_base_url
            FROM chat_ai_provider p
            LEFT JOIN chat_ai_vendor v ON v.id = p.vendor_id
            ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (empty($rows)) {
            return;
        }
        $update = $this->pdo->prepare("UPDATE chat_ai_provider SET endpoint_path = :endpoint_path, base_url = :base_url WHERE id = :id");
        foreach ($rows as $row) {
            $caps = json_decode((string)($row['capabilities'] ?? '{}'), true);
            $caps = is_array($caps) ? ChatModelPresets::normalize($caps) : [];
            $currentEndpoint = trim((string)($row['endpoint_path'] ?? ''));
            $sourceUrl = (string)($row['base_url'] ?? '');
            if ($sourceUrl === '') {
                $sourceUrl = (string)($row['vendor_base_url'] ?? '');
            }
            $endpointPath = $currentEndpoint !== '' && $currentEndpoint !== ChatProviderEndpointResolver::DEFAULT_ENDPOINT
                ? $this->normalizeProviderEndpointPath($currentEndpoint)
                : ChatProviderEndpointResolver::endpointFromLegacy($sourceUrl, $caps);
            $update->execute([
                ':id' => (int)$row['id'],
                ':endpoint_path' => $endpointPath,
                ':base_url' => ChatProviderEndpointResolver::stripKnownEndpoint($sourceUrl),
            ]);
        }
    }

    private function ensureVisibilityRuleSchemaSupportsAllow(): void {
        $stmt = $this->pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'chat_user_model_visibility'");
        $sql = (string)($stmt ? $stmt->fetchColumn() : '');
        if ($stmt) {
            $stmt->closeCursor();
        }
        if ($sql !== '' && stripos($sql, "'allow'") !== false && stripos($sql, 'user_id, scope_type, scope_id, visibility') !== false) {
            return;
        }

        $rows = $this->pdo->query("SELECT id, user_id, scope_type, scope_id, visibility, created_at, updated_at FROM chat_user_model_visibility WHERE visibility IN ('deny', 'allow') ORDER BY id")
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $startedTransaction = !$this->pdo->inTransaction();
        if ($startedTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec('DROP TABLE IF EXISTS chat_user_model_visibility_new');
            $this->pdo->exec("CREATE TABLE chat_user_model_visibility_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                scope_type TEXT NOT NULL CHECK(scope_type IN ('vendor', 'model')),
                scope_id INTEGER NOT NULL,
                visibility TEXT NOT NULL DEFAULT 'deny' CHECK(visibility IN ('deny', 'allow')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE(user_id, scope_type, scope_id, visibility)
            )");

            $insert = $this->pdo->prepare("INSERT OR IGNORE INTO chat_user_model_visibility_new
                (id, user_id, scope_type, scope_id, visibility, created_at, updated_at)
                VALUES (:id, :user_id, :scope_type, :scope_id, :visibility, :created_at, :updated_at)");
            foreach ($rows as $row) {
                $insert->execute([
                    ':id' => (int)($row['id'] ?? 0),
                    ':user_id' => (int)($row['user_id'] ?? 0),
                    ':scope_type' => (string)($row['scope_type'] ?? 'model'),
                    ':scope_id' => (int)($row['scope_id'] ?? 0),
                    ':visibility' => (string)($row['visibility'] ?? 'deny'),
                    ':created_at' => (string)($row['created_at'] ?? app_now()),
                    ':updated_at' => (string)($row['updated_at'] ?? app_now()),
                ]);
            }

            $this->pdo->exec("DROP TABLE chat_user_model_visibility");
            $this->pdo->exec("ALTER TABLE chat_user_model_visibility_new RENAME TO chat_user_model_visibility");
            if ($startedTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo->exec('DROP TABLE IF EXISTS chat_user_model_visibility_new');
            throw $e;
        }
    }

    private function normalizeVisibilityScope(string $scopeType): string {
        return $scopeType === 'vendor' ? 'vendor' : 'model';
    }

    private function assertVisibilityScope(string $scopeType, int $scopeId): void {
        $this->ensureProviderSchema();
        if ($scopeId <= 0) {
            throw new InvalidArgumentException('对象不能为空');
        }
        if ($scopeType === 'vendor' && $this->getVendor($scopeId, false) === null) {
            throw new InvalidArgumentException('厂商不存在');
        }
        if ($scopeType === 'model' && $this->getProvider(false, $scopeId) === null) {
            throw new InvalidArgumentException('模型不存在');
        }
    }

    private function assertVisibilityUserAndScope(int $userId, string $scopeType, int $scopeId): void {
        if ($userId <= 0) {
            throw new InvalidArgumentException('用户不能为空');
        }
        $this->assertVisibilityScope($scopeType, $scopeId);
    }

    private function providerSelectSql(string $suffix): string {
        return "SELECT p.*,
                v.name AS vendor_name,
                v.provider_type AS vendor_provider_type,
                v.base_url AS vendor_base_url,
                v.api_key AS vendor_api_key,
                v.is_active AS vendor_is_active,
                v.is_visible AS vendor_is_visible,
                v.sort_order AS vendor_sort_order
            FROM chat_ai_provider p
            LEFT JOIN chat_ai_vendor v ON v.id = p.vendor_id
            {$suffix}";
    }

    private function isRuntimeUsable(?array $provider, ?int $userId = null): bool {
        if (!$provider || (int)($provider['is_active'] ?? 0) !== 1) {
            return false;
        }
        if ($userId !== null && !$this->isProviderVisibleByUserRules($provider, $userId)) {
            return false;
        }
        return trim((string)($provider['api_key'] ?? '')) !== ''
            && trim(ChatProviderEndpointResolver::resolveUrl($provider)) !== ''
            && trim((string)($provider['model'] ?? '')) !== '';
    }

    public function imageToolInputEnabledForUser(?int $userId = null): bool {
        $settings = $this->getAll(true);
        if (empty($settings['chat.image_tool_enabled'])) {
            return false;
        }

        $candidateIds = [];
        $analyzeProviderId = (int)($settings['chat.image_tool_analyze_provider_id'] ?? 0);
        if ($analyzeProviderId > 0) {
            $candidateIds[] = ['id' => $analyzeProviderId, 'purpose' => 'analyze'];
        }
        $editMode = trim((string)($settings['chat.image_tool_edit_provider_mode'] ?? 'generate'));
        $referenceProviderId = $editMode === 'generate'
            ? (int)($settings['chat.image_tool_generate_provider_id'] ?? 0)
            : (int)($settings['chat.image_tool_edit_provider_id'] ?? 0);
        if ($referenceProviderId > 0) {
            $candidateIds[] = ['id' => $referenceProviderId, 'purpose' => 'reference'];
        }
        foreach ($candidateIds as $candidate) {
            $provider = $this->getRuntimeProvider((int)$candidate['id'], $userId);
            if ($provider === null) {
                continue;
            }
            if ($userId !== null && !$this->isProviderVisibleByUserRules($provider, $userId)) {
                continue;
            }
            $route = ChatProviderEndpointResolver::routeType($provider);
            $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
            if ($candidate['purpose'] === 'analyze') {
                if (in_array($route, ['chat_completions', 'responses'], true) && !empty($caps['input']['image'])) {
                    return true;
                }
                continue;
            }
            if (in_array($route, ['chat_completions', 'responses', 'images_edits'], true)) {
                return true;
            }
        }
        return false;
    }

    private function isProviderVisibleByUserRules(array $provider, int $userId): bool {
        if ($userId <= 0) {
            return true;
        }
        $stmt = $this->pdo->prepare("SELECT scope_type, scope_id, visibility, user_id
            FROM chat_user_model_visibility
            WHERE (scope_type = 'model' AND scope_id = :model_id)
               OR (scope_type = 'vendor' AND scope_id = :vendor_id)");
        $stmt->execute([
            ':model_id' => (int)($provider['id'] ?? 0),
            ':vendor_id' => (int)($provider['vendor_id'] ?? 0),
        ]);
        $allowScopes = [];
        $allowedScopes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $scopeType = (string)($row['scope_type'] ?? '');
            $scopeId = (int)($row['scope_id'] ?? 0);
            $visibility = (string)($row['visibility'] ?? '');
            $rowUserId = (int)($row['user_id'] ?? 0);
            $scopeKey = $scopeType . ':' . $scopeId;
            if ($visibility === 'deny' && $rowUserId === $userId) {
                return false;
            }
            if ($visibility === 'allow') {
                $allowScopes[$scopeKey] = true;
                if ($rowUserId === $userId) {
                    $allowedScopes[$scopeKey] = true;
                }
            }
        }
        foreach (array_keys($allowScopes) as $scopeKey) {
            if (empty($allowedScopes[$scopeKey])) {
                return false;
            }
        }
        return true;
    }

    private function findOrCreateVendorFromProviderInput(array $input, ?int $updatedBy): int {
        $baseUrl = $this->normalizeProviderBaseUrl((string)($input['base_url'] ?? ''));
        if ($baseUrl === '') {
            throw new InvalidArgumentException('请选择厂商，或填写接口地址以自动创建厂商');
        }
        $key = strtolower($baseUrl);
        $stmt = $this->pdo->prepare("SELECT id FROM chat_ai_vendor WHERE lower(base_url) = :base_url LIMIT 1");
        $stmt->execute([':base_url' => $key]);
        $found = $stmt->fetchColumn();
        if ($found !== false) {
            return (int)$found;
        }
        $vendor = $this->saveVendor([
            'name' => $this->vendorNameFromUrl($baseUrl),
            'provider_type' => $input['provider_type'] ?? 'openai_compatible',
            'base_url' => $baseUrl,
            'api_key' => $input['api_key'] ?? '',
            'capabilities' => $input['capabilities'] ?? null,
            'is_active' => 1,
            'is_visible' => 1,
        ], $updatedBy);
        return (int)$vendor['id'];
    }

    private function normalizeProviderBaseUrl(string $baseUrl): string {
        $baseUrl = trim($baseUrl);
        if ($baseUrl === '') {
            return '';
        }
        return ChatProviderEndpointResolver::stripKnownEndpoint($baseUrl);
    }

    private function normalizeProviderEndpointPath(string $endpointPath): string {
        return ChatProviderEndpointResolver::normalizeEndpointPath($endpointPath);
    }

    private function vendorKey(string $baseUrl): string {
        return strtolower($this->normalizeProviderBaseUrl($baseUrl));
    }

    private function vendorNameFromUrl(string $baseUrl): string {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            return $host;
        }
        return $baseUrl !== '' ? $baseUrl : '默认厂商';
    }

    private function normalizeSettingValue($value, string $type): string {
        if ($type === 'boolean') {
            return !empty($value) && !in_array(strtolower((string)$value), ['0', 'false', 'off', 'no'], true) ? 'true' : 'false';
        }
        if ($type === 'integer') {
            return (string)max(0, (int)$value);
        }
        if ($type === 'float') {
            return (string)max(0.0, (float)$value);
        }
        return trim((string)$value);
    }

    private function castValue(string $value, string $type) {
        if ($type === 'boolean') {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }
        if ($type === 'integer') {
            return max(0, (int)$value);
        }
        if ($type === 'float') {
            return max(0.0, (float)$value);
        }
        return $value;
    }

    private function normalizeJsonInput($value): string {
        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new InvalidArgumentException('JSON 编码失败');
            }
            return $encoded;
        }
        $text = trim((string)$value);
        if ($text === '') {
            $text = '{}';
        }
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('扩展参数和请求头必须是 JSON 对象');
        }
        return json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function decodeJsonObject(string $json): array {
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function normalizeCapabilitiesInput($value, string $modelId, int $contextWindow, int $maxOutputTokens): string {
        if ($value === null || $value === '' || (is_string($value) && trim($value) === '')) {
            $caps = ChatModelPresets::defaultsForModel($modelId);
        } else {
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (!is_array($decoded)) {
                    throw new InvalidArgumentException('能力描述必须是 JSON 对象');
                }
                $value = $decoded;
            }
            if (!is_array($value)) {
                throw new InvalidArgumentException('能力描述必须是对象');
            }
            $caps = ChatModelPresets::normalize($value);
        }
        if ($contextWindow > 0) {
            $caps['limits']['context_window'] = $contextWindow;
        }
        if ($maxOutputTokens > 0) {
            $caps['limits']['max_output_tokens'] = $maxOutputTokens;
        }
        unset($caps['output']['image_api']);
        return json_encode($caps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function columnExists(string $table, string $column): bool {
        try {
            $stmt = $this->pdo->query('PRAGMA table_info(' . $table . ')');
            foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
                if ((string)$row['name'] === $column) {
                    return true;
                }
            }
        } catch (Throwable $e) {
        }
        return false;
    }

    public static function maskSecret(string $secret): string {
        if ($secret === '') {
            return '';
        }
        return strlen($secret) > 8 ? substr($secret, 0, 4) . '****' . substr($secret, -4) : '****';
    }
}
