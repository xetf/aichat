<?php

require_once __DIR__ . '/../classes/ChatProviderEndpointResolver.php';
require_once __DIR__ . '/../classes/ChatModelPresets.php';

return new class() {
    public function up(PDO $pdo): void {
        if (!$this->columnExists($pdo, 'chat_ai_provider', 'endpoint_path')) {
            $pdo->exec("ALTER TABLE chat_ai_provider ADD COLUMN endpoint_path TEXT NOT NULL DEFAULT '/v1/chat/completions'");
        }

        $vendors = [];
        if ($this->tableExists($pdo, 'chat_ai_vendor')) {
            foreach ($pdo->query("SELECT id, base_url FROM chat_ai_vendor")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $vendor) {
                $vendors[(int)$vendor['id']] = (string)($vendor['base_url'] ?? '');
            }
        }

        $providerRows = $pdo->query("SELECT id, vendor_id, base_url, endpoint_path, capabilities FROM chat_ai_provider ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $updateProvider = $pdo->prepare("UPDATE chat_ai_provider SET endpoint_path = :endpoint_path, base_url = :base_url WHERE id = :id");
        $vendorRoots = [];
        foreach ($providerRows as $row) {
            $caps = json_decode((string)($row['capabilities'] ?? '{}'), true);
            $caps = is_array($caps) ? ChatModelPresets::normalize($caps) : [];
            $legacyBase = (string)($row['base_url'] ?? '');
            $vendorId = (int)($row['vendor_id'] ?? 0);
            $vendorBase = $vendors[$vendorId] ?? '';
            $sourceUrl = $legacyBase !== '' ? $legacyBase : $vendorBase;
            $currentEndpoint = trim((string)($row['endpoint_path'] ?? ''));
            $endpointPath = $currentEndpoint !== '' && $currentEndpoint !== ChatProviderEndpointResolver::DEFAULT_ENDPOINT
                ? ChatProviderEndpointResolver::normalizeEndpointPath($currentEndpoint)
                : ChatProviderEndpointResolver::endpointFromLegacy($sourceUrl, $caps);
            $baseRoot = ChatProviderEndpointResolver::stripKnownEndpoint($sourceUrl);
            $updateProvider->execute([
                ':id' => (int)$row['id'],
                ':endpoint_path' => $endpointPath,
                ':base_url' => $baseRoot,
            ]);
            if ($vendorId > 0 && $baseRoot !== '') {
                $vendorRoots[$vendorId] = $baseRoot;
            }
        }

        if ($this->tableExists($pdo, 'chat_ai_vendor')) {
            $updateVendor = $pdo->prepare("UPDATE chat_ai_vendor SET base_url = :base_url WHERE id = :id");
            foreach ($vendors as $vendorId => $baseUrl) {
                $root = $vendorRoots[$vendorId] ?? ChatProviderEndpointResolver::stripKnownEndpoint($baseUrl);
                if ($root !== '') {
                    $updateVendor->execute([':id' => $vendorId, ':base_url' => $root]);
                }
            }
        }
    }

    public function down(PDO $pdo): void {
    }

    private function tableExists(PDO $pdo, string $table): bool {
        $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=:name");
        $stmt->execute([':name' => $table]);
        return (bool)$stmt->fetchColumn();
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool {
        try {
            $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
            foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
                if ((string)$row['name'] === $column) {
                    return true;
                }
            }
        } catch (Throwable $e) {
        }
        return false;
    }
};
