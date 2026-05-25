<?php

class ChatMemoryV2MigrationService {
    private PDO $legacyPdo;
    private ChatMemoryV2Store $store;
    private ChatMemoryV2ChangeLogRepository $changeLog;

    public function __construct(PDO $legacyPdo, ChatMemoryV2Store $store, ChatMemoryV2ChangeLogRepository $changeLog) {
        $this->legacyPdo = $legacyPdo;
        $this->store = $store;
        $this->changeLog = $changeLog;
    }

    public function migrate(array $options = []): array {
        $dryRun = !empty($options['dry_run']);
        $limit = max(0, (int)($options['limit'] ?? 0));
        $stats = [
            'dry_run' => $dryRun,
            'scanned' => 0,
            'imported' => 0,
            'active' => 0,
            'pending' => 0,
            'archived' => 0,
            'skipped' => 0,
            'errors' => 0,
            'error_messages' => [],
        ];

        if (!$this->legacyTableExists()) {
            $stats['error_messages'][] = 'legacy chat_memories table does not exist';
            return $stats;
        }

        $sql = "SELECT * FROM chat_memories WHERE deleted_at IS NULL ORDER BY user_id ASC, id ASC";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }
        $rows = $this->legacyPdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            $stats['scanned']++;
            $legacyId = (int)($row['id'] ?? 0);
            $userId = (int)($row['user_id'] ?? 0);
            $content = trim((string)($row['content'] ?? ''));
            if ($legacyId <= 0 || $userId <= 0 || $content === '') {
                $stats['skipped']++;
                continue;
            }
            if ($this->store->findByLegacyId($userId, $legacyId) !== null) {
                $stats['skipped']++;
                continue;
            }
            $status = $this->statusForLegacyRow($row);
            $kind = $this->kindForLegacyRow($row);
            $source = $this->sourceForLegacyRow($row);
            $stats[$status] = (int)($stats[$status] ?? 0) + 1;
            if ($dryRun) {
                continue;
            }
            try {
                $created = $this->store->create($userId, $content, [
                    'status' => $status,
                    'kind' => $kind,
                    'source' => $source,
                    'confidence' => isset($row['confidence']) ? (float)$row['confidence'] : 0.8,
                    'importance' => isset($row['weight']) ? (int)$row['weight'] : 0,
                    'legacy_memory_id' => $legacyId,
                    'created_by' => in_array($source, ['manual', 'imported'], true) ? 'user' : 'migration',
                    'created_at' => (string)($row['created_at'] ?? app_now()),
                    'updated_at' => (string)($row['updated_at'] ?? app_now()),
                    'metadata' => [
                        'legacy' => [
                            'source' => (string)($row['source'] ?? ''),
                            'origin' => (string)($row['origin'] ?? ''),
                            'category' => (string)($row['category'] ?? ''),
                            'memory_type' => (string)($row['memory_type'] ?? ''),
                            'governance_status' => (string)($row['governance_status'] ?? ''),
                            'subject_key' => (string)($row['subject_key'] ?? ''),
                            'expires_at' => (string)($row['expires_at'] ?? ''),
                            'enabled' => (int)($row['enabled'] ?? 1),
                        ],
                    ],
                ]);
                $stats['imported']++;
                $this->changeLog->record($userId, 'legacy_import', (int)($created['id'] ?? 0), 0, [], $created, ['legacy_memory_id' => $legacyId]);
            } catch (Throwable $e) {
                $stats['errors']++;
                if (count($stats['error_messages']) < 10) {
                    $stats['error_messages'][] = 'legacy #' . $legacyId . ': ' . $e->getMessage();
                }
            }
        }

        return $stats;
    }

    private function legacyTableExists(): bool {
        $stmt = $this->legacyPdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='chat_memories'");
        return (bool)$stmt->fetchColumn();
    }

    private function statusForLegacyRow(array $row): string {
        $enabled = (int)($row['enabled'] ?? 1) === 1;
        if (!$enabled) {
            return 'archived';
        }
        $memoryType = strtolower(trim((string)($row['memory_type'] ?? '')));
        $governance = strtolower(trim((string)($row['governance_status'] ?? '')));
        $source = strtolower(trim((string)($row['source'] ?? '')));
        $origin = strtolower(trim((string)($row['origin'] ?? '')));
        $expiresAt = trim((string)($row['expires_at'] ?? ''));
        if ($memoryType === 'temporary_state' || $this->looksTemporary($row) || $this->isExpired($expiresAt)) {
            return 'archived';
        }
        if ($governance === 'provisional' || in_array($source, ['auto', 'system'], true) || strpos($origin, 'auto:') === 0) {
            return 'archived';
        }
        if (in_array($source, ['manual', 'imported', ''], true) || in_array($origin, ['manual', 'imported', ''], true)) {
            return 'active';
        }
        return 'archived';
    }

    private function kindForLegacyRow(array $row): string {
        $type = strtolower(trim((string)($row['memory_type'] ?? '')));
        return ChatMemoryV2Store::normalizeKind($type);
    }

    private function sourceForLegacyRow(array $row): string {
        $source = strtolower(trim((string)($row['source'] ?? '')));
        $origin = strtolower(trim((string)($row['origin'] ?? '')));
        $candidate = $source !== '' ? $source : $origin;
        if ($candidate === '') {
            return 'manual';
        }
        if (strpos($candidate, 'auto:') === 0 || in_array($candidate, ['auto', 'system', 'extractor'], true)) {
            return 'auto';
        }
        if (in_array($candidate, ['manual', 'imported'], true)) {
            return $candidate;
        }
        return $candidate;
    }

    private function looksTemporary(array $row): bool {
        $text = strtolower(trim((string)($row['content'] ?? '') . ' ' . (string)($row['category'] ?? '') . ' ' . (string)($row['subject_key'] ?? '')));
        if ($text === '') {
            return false;
        }
        return (bool)preg_match('/(today|tomorrow|yesterday|now|temporary|current|mood|刚才|今天|明天|昨天|现在|正在|马上|心情|临时|短期)/iu', $text);
    }

    private function isExpired(string $timestamp): bool {
        $timestamp = trim($timestamp);
        if ($timestamp === '') {
            return false;
        }
        try {
            $dt = new DateTimeImmutable($timestamp, new DateTimeZone(ChatContextTime::TIMEZONE));
            return $dt->getTimestamp() < time();
        } catch (Throwable $e) {
            return false;
        }
    }
}
