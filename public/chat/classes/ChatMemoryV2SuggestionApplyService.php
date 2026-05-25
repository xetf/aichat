<?php

class ChatMemoryV2SuggestionApplyService {
    private ChatMemoryV2Store $store;
    private ChatMemoryV2SuggestionRepository $suggestions;
    private ChatMemoryV2ChangeLogRepository $changeLog;
    private float $autoApplyThreshold;
    private ?ChatSettingsRepository $settingsRepo;

    public function __construct(
        ChatMemoryV2Store $store,
        ChatMemoryV2SuggestionRepository $suggestions,
        ChatMemoryV2ChangeLogRepository $changeLog,
        float $autoApplyThreshold = 0.88,
        ?ChatSettingsRepository $settingsRepo = null
    ) {
        $this->store = $store;
        $this->suggestions = $suggestions;
        $this->changeLog = $changeLog;
        $this->autoApplyThreshold = max(0.0, min(1.0, $autoApplyThreshold));
        $this->settingsRepo = $settingsRepo;
    }

    public function apply(array $suggestion, array $options = []): array {
        $dryRun = !empty($options['dry_run']);
        $force = !empty($options['force']);
        $suggestionId = (int)($suggestion['id'] ?? 0);
        $userId = (int)($suggestion['user_id'] ?? 0);
        $action = ChatMemoryV2SuggestionRepository::normalizeAction((string)($suggestion['action'] ?? 'create'));
        $status = strtolower(trim((string)($suggestion['status'] ?? 'pending')));
        $content = trim((string)($suggestion['content'] ?? ''));
        $targetMemoryId = max(0, (int)($suggestion['target_memory_id'] ?? 0));
        $confidence = max(0.0, min(1.0, (float)($suggestion['confidence'] ?? 0.0)));

        if ($suggestionId <= 0 || $userId <= 0) {
            return $this->result('failed', 'INVALID_SUGGESTION', 'Invalid memory suggestion.', $suggestionId);
        }
        if ($status !== 'pending') {
            return $this->result($status, 'SUGGESTION_NOT_PENDING', 'Suggestion is not pending.', $suggestionId);
        }
        if (!$force && $confidence < $this->autoApplyThreshold) {
            return $this->pending($suggestionId, 'LOW_CONFIDENCE', 'Confidence is below auto-apply threshold.');
        }
        if ($action === 'delete') {
            return $this->pending($suggestionId, 'DELETE_UNSUPPORTED', 'Hard delete is not allowed for Memory V2 suggestions.');
        }

        if ($action === 'skip') {
            if (!$dryRun) {
                $this->suggestions->markStatus($suggestionId, $userId, 'skipped');
                $this->changeLog->record($userId, 'suggestion_skip', $targetMemoryId, $suggestionId, [], [], [
                    'reason' => (string)($suggestion['reason'] ?? ''),
                    'auto_applied' => true,
                ]);
            }
            return [
                'status' => 'skipped',
                'code' => 'SUGGESTION_SKIPPED',
                'message' => 'Suggestion skipped.',
                'suggestion_id' => $suggestionId,
                'memory_id' => $targetMemoryId,
                'dry_run' => $dryRun,
            ];
        }

        if (in_array($action, ['create', 'update', 'rewrite'], true) && $content === '') {
            return $this->pending($suggestionId, 'CONTENT_REQUIRED', 'Suggestion content is required.');
        }

        if ($action === 'create') {
            return $this->applyCreate($suggestion, $dryRun);
        }
        if (in_array($action, ['update', 'rewrite'], true)) {
            return $this->applyUpdate($suggestion, $dryRun, $action);
        }
        if ($action === 'merge') {
            return $this->applyMerge($suggestion, $dryRun);
        }
        if ($action === 'archive') {
            return $this->applyArchive($suggestion, $dryRun);
        }

        return $this->pending($suggestionId, 'ACTION_UNSUPPORTED', 'Unsupported suggestion action.');
    }

    private function applyCreate(array $suggestion, bool $dryRun): array {
        $suggestionId = (int)$suggestion['id'];
        $userId = (int)$suggestion['user_id'];
        $content = trim((string)$suggestion['content']);
        $existing = $this->store->findByNormalizedContent($userId, $content);
        if ($existing !== null && (string)($existing['status'] ?? '') !== 'archived') {
            $memoryId = (int)($existing['id'] ?? 0);
            if (!$dryRun) {
                $this->suggestions->markStatus($suggestionId, $userId, 'skipped');
                $this->changeLog->record($userId, 'suggestion_skip_duplicate', $memoryId, $suggestionId, $existing, $existing, [
                    'auto_applied' => true,
                ]);
            }
            return [
                'status' => 'skipped',
                'code' => 'DUPLICATE_MEMORY',
                'message' => 'An identical memory already exists.',
                'suggestion_id' => $suggestionId,
                'memory_id' => $memoryId,
                'dry_run' => $dryRun,
            ];
        }

        $suggestionSource = trim((string)($suggestion['source'] ?? 'agent'));
        if ($suggestionSource === '') {
            $suggestionSource = 'agent';
        }
        $fields = [
            'status' => 'active',
            'kind' => $this->kindFromSuggestion($suggestion),
            'source' => $suggestionSource,
            'created_by' => strpos($suggestionSource, 'auto_') === 0 ? 'system' : 'agent',
            'confidence' => (float)($suggestion['confidence'] ?? 0.8),
            'metadata' => $this->metadataFromSuggestion($suggestion, 'create'),
        ];
        if ($dryRun) {
            return [
                'status' => 'applied',
                'code' => 'WOULD_CREATE_MEMORY',
                'message' => 'Would create active memory.',
                'suggestion_id' => $suggestionId,
                'memory_id' => 0,
                'dry_run' => true,
            ];
        }

        $created = $this->store->create($userId, $content, $fields);
        $memoryId = (int)($created['id'] ?? 0);
        $this->suggestions->markStatus($suggestionId, $userId, 'applied');
        $this->changeLog->record($userId, 'suggestion_apply_create', $memoryId, $suggestionId, [], $created, [
            'auto_applied' => true,
        ]);
        return [
            'status' => 'applied',
            'code' => 'MEMORY_CREATED',
            'message' => 'Memory suggestion applied as active memory.',
            'suggestion_id' => $suggestionId,
            'memory_id' => $memoryId,
            'memory' => $created,
            'dry_run' => false,
        ];
    }

    private function applyMerge(array $suggestion, bool $dryRun): array {
        $suggestionId = (int)$suggestion['id'];
        $userId = (int)$suggestion['user_id'];
        $targetMemoryId = max(0, (int)($suggestion['target_memory_id'] ?? 0));
        $relatedIds = is_array($suggestion['related_memory_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $suggestion['related_memory_ids']), static fn(int $id): bool => $id > 0))
            : [];
        $payload = is_array($suggestion['payload'] ?? null) ? $suggestion['payload'] : [];
        $clusterItems = is_array($payload['cluster_items'] ?? null) ? $payload['cluster_items'] : [];
        $clusterIds = [];
        foreach ($clusterItems as $item) {
            if (is_array($item) && (int)($item['id'] ?? 0) > 0) {
                $clusterIds[] = (int)$item['id'];
            }
        }
        $ids = array_values(array_unique(array_filter(array_merge($relatedIds, [$targetMemoryId], $clusterIds), static fn(int $id): bool => $id > 0)));
        if (count($ids) < 2) {
            return $this->pending($suggestionId, 'MERGE_IDS_REQUIRED', 'Merge suggestions require at least two memories.');
        }

        $rows = [];
        foreach ($ids as $id) {
            $row = $this->store->findForUser($id, $userId);
            if (is_array($row) && in_array((string)($row['status'] ?? ''), ['active', 'pending'], true)) {
                $rows[(int)$row['id']] = $row;
            }
        }
        if (count($rows) < 2) {
            if (!$dryRun) {
                $this->suggestions->markStatus($suggestionId, $userId, 'skipped');
            }
            return [
                'status' => 'skipped',
                'code' => 'MERGE_ROWS_CHANGED',
                'message' => 'Merge memories are no longer available for review.',
                'suggestion_id' => $suggestionId,
                'memory_id' => 0,
                'dry_run' => $dryRun,
            ];
        }

        $primaryId = 0;
        foreach ($relatedIds as $id) {
            if (isset($rows[$id])) {
                $primaryId = $id;
                break;
            }
        }
        if ($primaryId <= 0) {
            $primaryId = (int)array_key_first($rows);
        }
        $primary = $rows[$primaryId] ?? reset($rows);
        $primaryId = (int)($primary['id'] ?? $primaryId);
        $archiveIds = array_values(array_filter(array_keys($rows), static fn(int $id): bool => $id !== $primaryId));
        $draftContent = trim((string)($suggestion['content'] ?? ''));
        if ($draftContent === '') {
            $draftContent = (string)($primary['content'] ?? '');
        }
        $mergeDraft = $this->modelMergeDraft($suggestion, array_values($rows), $draftContent);
        $mergedContent = trim((string)($mergeDraft['content'] ?? $draftContent));
        if ($mergedContent === '') {
            return $this->pending($suggestionId, 'MERGE_CONTENT_REQUIRED', 'Merged memory content is required.');
        }

        if ($dryRun) {
            return [
                'status' => 'applied',
                'code' => 'WOULD_MERGE_MEMORIES',
                'message' => 'Would update primary memory and archive merged memories.',
                'suggestion_id' => $suggestionId,
                'memory_id' => $primaryId,
                'archived_ids' => $archiveIds,
                'dry_run' => true,
            ];
        }

        $before = [
            'primary' => $primary,
            'merged' => array_values($rows),
        ];
        $mergeKind = trim((string)($mergeDraft['kind'] ?? ''));
        $updateFields = [
            'status' => 'active',
            'kind' => $mergeKind !== '' ? ChatMemoryV2Store::normalizeKind($mergeKind) : $this->kindFromSuggestion($suggestion, (string)($primary['kind'] ?? 'other')),
            'confidence' => max((float)($primary['confidence'] ?? 0.0), (float)($suggestion['confidence'] ?? 0.0), (float)($mergeDraft['confidence'] ?? 0.0)),
        ];
        if (ChatMemoryV2Store::contentHash((string)($primary['content'] ?? '')) !== ChatMemoryV2Store::contentHash($mergedContent)) {
            $updateFields['content'] = $mergedContent;
        }
        $updatedPrimary = $this->store->update($primaryId, $userId, $updateFields) ?: $primary;
        $archived = [];
        foreach ($archiveIds as $id) {
            $row = $rows[$id] ?? null;
            if (!is_array($row)) {
                continue;
            }
            $updated = $this->store->update($id, $userId, ['status' => 'archived']);
            if (is_array($updated)) {
                $archived[] = $updated;
            }
        }
        $this->suggestions->markStatus($suggestionId, $userId, 'applied');
        $this->changeLog->record($userId, 'suggestion_apply_merge', $primaryId, $suggestionId, $before, [
            'primary' => $updatedPrimary,
            'archived' => $archived,
        ], [
            'auto_applied' => false,
            'archived_ids' => $archiveIds,
            'model_merge' => $mergeDraft['model_merge'] ?? false,
            'merge_reason' => $mergeDraft['reason'] ?? '',
        ]);
        return [
            'status' => 'applied',
            'code' => 'MEMORIES_MERGED',
            'message' => 'Memory suggestion merged related memories.',
            'suggestion_id' => $suggestionId,
            'memory_id' => $primaryId,
            'memory' => $updatedPrimary,
            'archived_ids' => $archiveIds,
            'dry_run' => false,
        ];
    }

    private function applyUpdate(array $suggestion, bool $dryRun, string $action): array {
        $suggestionId = (int)$suggestion['id'];
        $userId = (int)$suggestion['user_id'];
        $content = trim((string)$suggestion['content']);
        $targetMemoryId = max(0, (int)($suggestion['target_memory_id'] ?? 0));
        if ($targetMemoryId <= 0) {
            return $this->pending($suggestionId, 'TARGET_REQUIRED', 'Update/rewrite suggestions require target_memory_id.');
        }
        $before = $this->store->findForUser($targetMemoryId, $userId);
        if ($before === null) {
            return $this->pending($suggestionId, 'TARGET_NOT_FOUND', 'Target memory was not found.');
        }
        $duplicate = $this->store->findByNormalizedContent($userId, $content);
        if ($duplicate !== null && (int)($duplicate['id'] ?? 0) !== $targetMemoryId && (string)($duplicate['status'] ?? '') !== 'archived') {
            if (!$dryRun) {
                $this->suggestions->markStatus($suggestionId, $userId, 'skipped');
                $this->changeLog->record($userId, 'suggestion_skip_duplicate', (int)$duplicate['id'], $suggestionId, $before, $duplicate, [
                    'auto_applied' => true,
                    'target_memory_id' => $targetMemoryId,
                ]);
            }
            return [
                'status' => 'skipped',
                'code' => 'DUPLICATE_MEMORY',
                'message' => 'Another identical active memory already exists.',
                'suggestion_id' => $suggestionId,
                'memory_id' => (int)$duplicate['id'],
                'dry_run' => $dryRun,
            ];
        }
        if (ChatMemoryV2Store::contentHash((string)($before['content'] ?? '')) === ChatMemoryV2Store::contentHash($content)) {
            if (!$dryRun) {
                $this->suggestions->markStatus($suggestionId, $userId, 'skipped');
                $this->changeLog->record($userId, 'suggestion_skip_no_change', $targetMemoryId, $suggestionId, $before, $before, [
                    'auto_applied' => true,
                ]);
            }
            return [
                'status' => 'skipped',
                'code' => 'NO_CHANGE',
                'message' => 'Target memory already has the proposed content.',
                'suggestion_id' => $suggestionId,
                'memory_id' => $targetMemoryId,
                'dry_run' => $dryRun,
            ];
        }
        if ($dryRun) {
            return [
                'status' => 'applied',
                'code' => 'WOULD_UPDATE_MEMORY',
                'message' => 'Would update target memory.',
                'suggestion_id' => $suggestionId,
                'memory_id' => $targetMemoryId,
                'dry_run' => true,
            ];
        }

        $updated = $this->store->update($targetMemoryId, $userId, [
            'content' => $content,
            'status' => 'active',
            'kind' => $this->kindFromSuggestion($suggestion, (string)($before['kind'] ?? 'other')),
            'confidence' => (float)($suggestion['confidence'] ?? ($before['confidence'] ?? 0.8)),
        ]) ?: [];
        $this->suggestions->markStatus($suggestionId, $userId, 'applied');
        $this->changeLog->record($userId, 'suggestion_apply_' . $action, $targetMemoryId, $suggestionId, $before, $updated, [
            'auto_applied' => true,
        ]);
        return [
            'status' => 'applied',
            'code' => 'MEMORY_UPDATED',
            'message' => 'Memory suggestion applied to target memory.',
            'suggestion_id' => $suggestionId,
            'memory_id' => $targetMemoryId,
            'memory' => $updated,
            'dry_run' => false,
        ];
    }

    private function applyArchive(array $suggestion, bool $dryRun): array {
        $suggestionId = (int)$suggestion['id'];
        $userId = (int)$suggestion['user_id'];
        $targetMemoryId = max(0, (int)($suggestion['target_memory_id'] ?? 0));
        if ($targetMemoryId <= 0) {
            return $this->pending($suggestionId, 'TARGET_REQUIRED', 'Archive suggestions require target_memory_id.');
        }
        $before = $this->store->findForUser($targetMemoryId, $userId);
        if ($before === null) {
            return $this->pending($suggestionId, 'TARGET_NOT_FOUND', 'Target memory was not found.');
        }
        if ((string)($before['status'] ?? '') === 'archived') {
            if (!$dryRun) {
                $this->suggestions->markStatus($suggestionId, $userId, 'skipped');
                $this->changeLog->record($userId, 'suggestion_skip_already_archived', $targetMemoryId, $suggestionId, $before, $before, [
                    'auto_applied' => true,
                ]);
            }
            return [
                'status' => 'skipped',
                'code' => 'ALREADY_ARCHIVED',
                'message' => 'Target memory is already archived.',
                'suggestion_id' => $suggestionId,
                'memory_id' => $targetMemoryId,
                'dry_run' => $dryRun,
            ];
        }
        if ($dryRun) {
            return [
                'status' => 'applied',
                'code' => 'WOULD_ARCHIVE_MEMORY',
                'message' => 'Would archive target memory.',
                'suggestion_id' => $suggestionId,
                'memory_id' => $targetMemoryId,
                'dry_run' => true,
            ];
        }
        $updated = $this->store->update($targetMemoryId, $userId, ['status' => 'archived']) ?: [];
        $this->suggestions->markStatus($suggestionId, $userId, 'applied');
        $this->changeLog->record($userId, 'suggestion_apply_archive', $targetMemoryId, $suggestionId, $before, $updated, [
            'auto_applied' => true,
        ]);
        return [
            'status' => 'applied',
            'code' => 'MEMORY_ARCHIVED',
            'message' => 'Memory suggestion archived target memory.',
            'suggestion_id' => $suggestionId,
            'memory_id' => $targetMemoryId,
            'memory' => $updated,
            'dry_run' => false,
        ];
    }

    private function pending(int $suggestionId, string $code, string $message): array {
        return [
            'status' => 'pending_review',
            'code' => $code,
            'message' => $message,
            'suggestion_id' => $suggestionId,
            'memory_id' => 0,
            'dry_run' => false,
        ];
    }

    private function result(string $status, string $code, string $message, int $suggestionId = 0): array {
        return [
            'status' => $status,
            'code' => $code,
            'message' => $message,
            'suggestion_id' => $suggestionId,
            'memory_id' => 0,
            'dry_run' => false,
        ];
    }

    private function modelMergeDraft(array $suggestion, array $rows, string $fallbackContent): array {
        if ($this->settingsRepo === null || count($rows) < 2) {
            return ['content' => $fallbackContent, 'model_merge' => false, 'reason' => 'model unavailable'];
        }
        try {
            $userId = (int)($suggestion['user_id'] ?? 0);
            $provider = method_exists($this->settingsRepo, 'getMemoryRuntimeProviderForUser')
                ? $this->settingsRepo->getMemoryRuntimeProviderForUser($userId)
                : $this->settingsRepo->getMemoryRuntimeProvider();
            if ($provider === null) {
                return ['content' => $fallbackContent, 'model_merge' => false, 'reason' => 'provider unavailable'];
            }
            $payload = array_map(static function (array $row): array {
                return [
                    'id' => (int)($row['id'] ?? 0),
                    'content' => (string)($row['content'] ?? ''),
                    'kind' => (string)($row['kind'] ?? ''),
                    'status' => (string)($row['status'] ?? ''),
                ];
            }, $rows);
            $client = new ChatAIClient($provider);
            $result = $client->completeMessages([
                ['role' => 'system', 'content' => implode("\n", [
                    '你是长期记忆合并助手。',
                    '你只负责把几条语义相似的长期记忆合并为一条更简洁、准确、无重复的新记忆。',
                    '必须保留确定的长期事实、偏好、项目背景或长期指令；不要编造输入中没有的信息。',
                    '如果几条记忆并不冲突但各有细节，可以合并成一句或两句；如果有冲突，保留更明确/更新的信息并在 reason 中说明。',
                    '严格输出 JSON 对象，不要 markdown，不要解释文字。',
                    '格式：{"content":"合并后的记忆","kind":"fact|preference|project|instruction|other","confidence":0.8,"reason":"一句中文理由"}',
                ])],
                ['role' => 'user', 'content' => json_encode([
                    'merge_suggestion_id' => (int)($suggestion['id'] ?? 0),
                    'fallback_content' => $fallbackContent,
                    'memories' => $payload,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            ], [
                'temperature' => 0.1,
                'timeout_seconds' => 180,
                'disable_reasoning' => true,
                'call_purpose' => 'memory_v2_merge',
            ]);
            if (!is_array($result) || (string)($result['status'] ?? '') !== 'success') {
                return ['content' => $fallbackContent, 'model_merge' => false, 'reason' => (string)($result['message'] ?? 'model failed')];
            }
            $raw = trim((string)($result['data'] ?? ''));
            $decoded = $this->extractJsonObject($raw);
            $content = trim((string)($decoded['content'] ?? ''));
            if ($content === '') {
                return ['content' => $fallbackContent, 'model_merge' => false, 'reason' => 'model returned empty content'];
            }
            return [
                'content' => $content,
                'kind' => ChatMemoryV2Store::normalizeKind((string)($decoded['kind'] ?? 'other')),
                'confidence' => max(0.0, min(1.0, (float)($decoded['confidence'] ?? ($suggestion['confidence'] ?? 0.8)))),
                'reason' => trim((string)($decoded['reason'] ?? '')),
                'model_merge' => true,
                'provider' => $result['provider'] ?? null,
            ];
        } catch (Throwable $e) {
            if (class_exists('AppLogger')) {
                AppLogger::warning('CHAT_MEMORY_V2_MERGE_MODEL_FAILED', ['message' => $e->getMessage(), 'suggestion_id' => (int)($suggestion['id'] ?? 0)]);
            }
            return ['content' => $fallbackContent, 'model_merge' => false, 'reason' => $e->getMessage()];
        }
    }

    private function extractJsonObject(string $raw): array {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $raw, $m)) {
            $raw = trim($m[1]);
        }
        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');
        if ($start !== false && $end !== false && $end >= $start) {
            $raw = substr($raw, $start, $end - $start + 1);
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function kindFromSuggestion(array $suggestion, string $fallback = ''): string {
        $payload = is_array($suggestion['payload'] ?? null) ? $suggestion['payload'] : [];
        $args = is_array($payload['original_arguments'] ?? null) ? $payload['original_arguments'] : [];
        $kind = trim((string)($args['kind'] ?? ''));
        if ($kind === '') {
            $kind = trim((string)($payload['review']['kind'] ?? ''));
        }
        if ($kind === '') {
            $kind = trim((string)($payload['metadata']['kind'] ?? ''));
        }
        if ($kind === '') {
            $kind = trim((string)($payload['merge_draft']['kind'] ?? ''));
        }
        if ($kind === '') {
            $content = (string)($suggestion['content'] ?? '');
            if (preg_match('/(\x{540d}\x{5b57}|\x{53eb}|name)/iu', $content)) {
                $kind = 'fact';
            } else {
                $kind = $fallback !== '' ? $fallback : ChatContextFormatter::inferMemoryType($content);
            }
        }
        return ChatMemoryV2Store::normalizeKind($kind);
    }

    private function metadataFromSuggestion(array $suggestion, string $appliedAction): array {
        return [
            'source' => (string)($suggestion['source'] ?? 'agent_tool'),
            'suggestion_id' => (int)($suggestion['id'] ?? 0),
            'suggestion_action' => (string)($suggestion['action'] ?? ''),
            'applied_action' => $appliedAction,
            'reason' => (string)($suggestion['reason'] ?? ''),
            'model' => (string)($suggestion['model'] ?? ''),
            'payload' => is_array($suggestion['payload'] ?? null) ? $suggestion['payload'] : [],
        ];
    }
}
