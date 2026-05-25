<?php

class ChatMemoryV2SemanticReviewService {
    private ChatMemoryV2Store $store;
    private ChatMemoryV2SuggestionRepository $suggestions;
    private ChatMemoryV2ChangeLogRepository $changeLog;
    private ChatSettingsRepository $settingsRepo;

    public function __construct(
        ChatMemoryV2Store $store,
        ChatMemoryV2SuggestionRepository $suggestions,
        ChatMemoryV2ChangeLogRepository $changeLog,
        ChatSettingsRepository $settingsRepo
    ) {
        $this->store = $store;
        $this->suggestions = $suggestions;
        $this->changeLog = $changeLog;
        $this->settingsRepo = $settingsRepo;
    }

    public function review(int $userId, string $content, array $options = []): array {
        $content = trim($content);
        $actionHint = ChatMemoryV2SuggestionRepository::normalizeAction((string)($options['action'] ?? 'create'));
        if ($userId <= 0) {
            return $this->failed('INVALID_USER', 'Invalid user ID.');
        }
        if ($content === '' && $actionHint !== 'archive') {
            return $this->failed('CONTENT_REQUIRED', 'Memory content is required.');
        }

        $targetMemoryId = max(0, (int)($options['target_memory_id'] ?? 0));
        $confidence = isset($options['confidence']) ? max(0.0, min(1.0, (float)$options['confidence'])) : 0.5;
        $relatedMemoryIds = is_array($options['related_memory_ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $options['related_memory_ids']), static fn(int $id): bool => $id > 0))
            : [];
        $reason = trim((string)($options['reason'] ?? ''));
        $kind = trim((string)($options['kind'] ?? ''));
        $source = trim((string)($options['source'] ?? 'agent'));
        $model = trim((string)($options['model'] ?? ''));
        $metadata = is_array($options['metadata'] ?? null) ? $options['metadata'] : [];
        $embeddingClient = $this->embeddingClient($userId);
        $embeddingResult = null;

        if ($embeddingClient !== null && $content !== '') {
            $embeddingResult = $embeddingClient->embedOne($content);
        }

        $candidateRows = $this->findSimilarCandidates($userId, $content, $embeddingResult);
        $decision = $this->decide($content, $candidateRows, [
            'user_id' => $userId,
            'action' => $actionHint,
            'target_memory_id' => $targetMemoryId,
            'confidence' => $confidence,
            'related_memory_ids' => $relatedMemoryIds,
            'reason' => $reason,
            'kind' => $kind,
            'source' => $source,
            'model' => $model,
            'metadata' => $metadata,
            'embedding_result' => $embeddingResult,
        ]);
        $suggestionContent = trim((string)($decision['content'] ?? $content));
        if ($suggestionContent === '' && $actionHint !== 'archive') {
            $suggestionContent = $content;
        }

        $suggestion = $this->suggestions->create($userId, $decision['action'], $suggestionContent, [
            'target_memory_id' => (int)($decision['target_memory_id'] ?? 0),
            'related_memory_ids' => $decision['related_memory_ids'] ?? [],
            'confidence' => (float)($decision['confidence'] ?? $confidence),
            'reason' => (string)($decision['reason'] ?? $reason),
            'source' => $source,
            'model' => $model,
            'payload' => [
                'review' => $decision,
                'metadata' => $metadata,
                'similar_candidates' => $candidateRows,
                'embedding' => is_array($embeddingResult) ? [
                    'status' => (string)($embeddingResult['status'] ?? 'error'),
                    'dim' => (int)($embeddingResult['dim'] ?? 0),
                    'model' => (string)($embeddingResult['model'] ?? ''),
                ] : null,
                'review_threshold' => $this->floatSetting('chat.memory_v2_review_threshold', 0.5),
            ],
        ]);

        $autoApplyThreshold = $this->floatSetting('chat.memory_v2_auto_apply_threshold', 0.88);
        $apply = new ChatMemoryV2SuggestionApplyService($this->store, $this->suggestions, $this->changeLog, $autoApplyThreshold, $this->settingsRepo);
        $applied = $apply->apply($suggestion);
        $embeddingIndex = null;
        if (in_array((string)($applied['status'] ?? ''), ['applied'], true) && is_array($applied['memory'] ?? null)) {
            $embeddingIndex = $this->indexMemoryIfPossible($userId, [$applied['memory']]);
        }

        return [
            'status' => 'ok',
            'suggestion' => $suggestion,
            'applied' => $applied,
            'candidates' => $candidateRows,
            'embedding' => is_array($embeddingResult) ? $embeddingResult : null,
            'embedding_index' => $embeddingIndex,
        ];
    }

    public function indexMemoryIfPossible(int $userId, array $rows): ?array {
        if ($userId <= 0 || empty($rows)) {
            return null;
        }
        try {
            $provider = method_exists($this->settingsRepo, 'getEmbeddingRuntimeProviderForUser')
                ? $this->settingsRepo->getEmbeddingRuntimeProviderForUser($userId)
                : $this->settingsRepo->getEmbeddingRuntimeProvider();
            if ($provider === null) {
                return null;
            }
            $client = new ChatEmbeddingClient($provider);
            if (trim((string)$client->getModel()) === '') {
                return null;
            }
            $service = new ChatMemoryV2EmbeddingService($this->store, $client);
            return $service->indexBatch($userId, $rows);
        } catch (Throwable $e) {
            AppLogger::warning('CHAT_MEMORY_V2_AUTO_EMBED_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
            return null;
        }
    }

    private function decide(string $content, array $candidates, array $context): array {
        $action = ChatMemoryV2SuggestionRepository::normalizeAction((string)($context['action'] ?? 'create'));
        $targetMemoryId = max(0, (int)($context['target_memory_id'] ?? 0));
        $confidence = max(0.0, min(1.0, (float)($context['confidence'] ?? 0.5)));
        $relatedMemoryIds = is_array($context['related_memory_ids'] ?? null) ? $context['related_memory_ids'] : [];
        $reason = trim((string)($context['reason'] ?? ''));
        $kind = trim((string)($context['kind'] ?? ''));

        $modelDecision = $this->modelDecision($content, $candidates, $context);
        if (!empty($modelDecision)) {
            return $modelDecision;
        }

        if (!empty($candidates)) {
            $best = $candidates[0];
            $bestId = (int)($best['id'] ?? 0);
            $bestScore = (float)($best['score'] ?? 0.0);
            if ($bestId > 0 && $bestScore >= 0.92 && $action === 'create') {
                $action = 'skip';
                $targetMemoryId = $bestId;
                $confidence = max($confidence, $bestScore);
                $reason = $reason !== '' ? $reason : 'Semantic duplicate detected.';
            } elseif ($bestId > 0 && $bestScore >= 0.82 && in_array($action, ['create', 'rewrite'], true)) {
                $action = 'update';
                $targetMemoryId = $bestId;
                $confidence = max($confidence, $bestScore);
                if (!in_array($bestId, $relatedMemoryIds, true)) {
                    $relatedMemoryIds[] = $bestId;
                }
                $reason = $reason !== '' ? $reason : 'Semantically similar memory exists; updating target memory.';
            }
        }

        if ($action === 'archive' && $confidence < 0.88) {
            return [
                'action' => 'archive',
                'target_memory_id' => $targetMemoryId,
                'related_memory_ids' => $relatedMemoryIds,
                'confidence' => $confidence,
                'reason' => $reason !== '' ? $reason : 'Archive suggestion kept pending review.',
                'kind' => $kind,
            ];
        }

        if ($action === 'update' && $targetMemoryId <= 0 && !empty($candidates)) {
            $targetMemoryId = (int)($candidates[0]['id'] ?? 0);
        }

        if ($action === 'skip' && $targetMemoryId <= 0 && !empty($candidates)) {
            $targetMemoryId = (int)($candidates[0]['id'] ?? 0);
        }

        return [
            'action' => $action,
            'target_memory_id' => $targetMemoryId,
            'related_memory_ids' => array_values(array_unique(array_filter(array_map('intval', $relatedMemoryIds), static fn(int $id): bool => $id > 0))),
            'confidence' => $confidence,
            'reason' => $reason !== '' ? $reason : 'Semantic review completed.',
            'kind' => $kind,
            'content' => $content,
        ];
    }

    private function modelDecision(string $content, array $candidates, array $context): array {
        $userId = max(0, (int)($context['user_id'] ?? 0));
        if ($userId <= 0 || $content === '') {
            return [];
        }
        try {
            $provider = method_exists($this->settingsRepo, 'getMemoryRuntimeProviderForUser')
                ? $this->settingsRepo->getMemoryRuntimeProviderForUser($userId)
                : $this->settingsRepo->getMemoryRuntimeProvider();
            if ($provider === null) {
                return [];
            }
            $client = new ChatAIClient($provider);
            $messages = [
                [
                    'role' => 'system',
                    'content' => implode("\n", [
                        '你是长期记忆 V2 的语义审核器。你的任务是判断一条候选记忆应当如何进入长期记忆库。',
                        '长期记忆只保留稳定事实、长期偏好、项目背景和长期指令；临时状态、一次性任务、当前心情、短期安排应跳过或低置信待审核。',
                        '你会看到候选记忆和向量召回的相似 active 记忆。请判断 create/update/rewrite/merge/archive/skip。',
                        '如果候选与已有记忆完全重复，选 skip。',
                        '如果候选补充或纠正某条已有记忆，选 update 或 rewrite，并填写 target_memory_id。',
                        '如果多条已有记忆应合并，选 merge；related_memory_ids 放保留为主记忆的 id，target_memory_id 放应被归并/归档的 id。',
                        '如果信息有歧义、时效不明、可能误合并，降低 confidence 到 0.5-0.87，让后台人工审核。',
                        '只有在语义很确定时才给 >=0.88；系统会自动应用高置信安全结果。',
                        '不要硬删除。严格输出 JSON 对象，不要 markdown。',
                        '结构：{"action":"create|update|rewrite|merge|archive|skip","content":"最终记忆内容","kind":"preference|fact|project|instruction|other","confidence":0.0,"target_memory_id":0,"related_memory_ids":[],"reason":"一句中文理由"}',
                    ]),
                ],
                [
                    'role' => 'user',
                    'content' => $this->buildDecisionPrompt($content, $candidates, $context),
                ],
            ];
            $result = $client->completeMessages($messages, [
                'temperature' => 0.1,
                'timeout_seconds' => 45,
            ]);
            if (!is_array($result) || ($result['status'] ?? '') !== 'success') {
                return [];
            }
            $decoded = $this->parseDecisionJson((string)($result['data'] ?? ''));
            if (empty($decoded)) {
                return [];
            }
            $action = ChatMemoryV2SuggestionRepository::normalizeAction((string)($decoded['action'] ?? 'create'));
            $decisionContent = trim((string)($decoded['content'] ?? $content));
            if ($decisionContent === '' && $action !== 'archive') {
                $decisionContent = $content;
            }
            $relatedIds = is_array($decoded['related_memory_ids'] ?? null)
                ? array_values(array_filter(array_map('intval', $decoded['related_memory_ids']), static fn(int $id): bool => $id > 0))
                : [];
            $targetMemoryId = max(0, (int)($decoded['target_memory_id'] ?? 0));
            $confidence = max(0.0, min(1.0, (float)($decoded['confidence'] ?? ($context['confidence'] ?? 0.5))));
            $reason = trim((string)($decoded['reason'] ?? ''));
            $kind = trim((string)($decoded['kind'] ?? ($context['kind'] ?? '')));
            return [
                'action' => $action,
                'content' => $decisionContent,
                'target_memory_id' => $targetMemoryId,
                'related_memory_ids' => array_values(array_unique($relatedIds)),
                'confidence' => $confidence,
                'reason' => $reason !== '' ? $reason : 'Memory model semantic review completed.',
                'kind' => $kind,
                'model_review' => true,
            ];
        } catch (Throwable $e) {
            AppLogger::warning('CHAT_MEMORY_V2_MODEL_REVIEW_FAILED', [
                'message' => $e->getMessage(),
                'user_id' => $userId,
            ]);
            return [];
        }
    }

    private function buildDecisionPrompt(string $content, array $candidates, array $context): string {
        $lines = [];
        $lines[] = '候选记忆：' . $content;
        $lines[] = '来源动作提示：' . ChatMemoryV2SuggestionRepository::normalizeAction((string)($context['action'] ?? 'create'));
        $lines[] = '来源置信度：' . number_format(max(0.0, min(1.0, (float)($context['confidence'] ?? 0.5))), 2, '.', '');
        $kind = trim((string)($context['kind'] ?? ''));
        if ($kind !== '') {
            $lines[] = '候选类型：' . $kind;
        }
        $reason = trim((string)($context['reason'] ?? ''));
        if ($reason !== '') {
            $lines[] = '来源理由：' . $reason;
        }
        $lines[] = '';
        $lines[] = '相似 active 记忆：';
        if (empty($candidates)) {
            $lines[] = '无';
        } else {
            foreach (array_slice($candidates, 0, 8) as $row) {
                $lines[] = '- memory_id=' . (int)($row['id'] ?? 0)
                    . ' score=' . number_format((float)($row['score'] ?? 0), 3, '.', '')
                    . ' kind=' . (string)($row['kind'] ?? 'other')
                    . ' confidence=' . number_format((float)($row['confidence'] ?? 0), 2, '.', '')
                    . "\n  content=" . (string)($row['content'] ?? '');
            }
        }
        return implode("\n", $lines);
    }

    private function parseDecisionJson(string $raw): array {
        $candidate = trim($raw);
        if ($candidate === '') {
            return [];
        }
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $candidate, $m)) {
            $candidate = trim($m[1]);
        }
        if ($candidate !== '' && $candidate[0] !== '{') {
            $start = strpos($candidate, '{');
            $end = strrpos($candidate, '}');
            if ($start !== false && $end !== false && $end > $start) {
                $candidate = substr($candidate, $start, $end - $start + 1);
            }
        }
        $decoded = json_decode($candidate, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function findSimilarCandidates(int $userId, string $content, ?array $embeddingResult): array {
        if ($userId <= 0 || $content === '') {
            return [];
        }
        $embeddingModel = $this->embeddingModel($userId);
        $rows = [];
        if ($embeddingModel !== '' && $embeddingResult !== null && ($embeddingResult['status'] ?? '') === 'success' && !empty($embeddingResult['vector'])) {
            $candidates = $this->store->listForEmbeddingRetrieval($userId, $embeddingModel, 200);
            $query = $embeddingResult['vector'];
            foreach ($candidates as $row) {
                $bytes = (string)($row['embedding'] ?? '');
                if ($bytes === '') {
                    continue;
                }
                $vec = ChatEmbeddingClient::unpack($bytes);
                $score = ChatEmbeddingClient::cosine($query, $vec);
                if ($score < 0) {
                    continue;
                }
                $rows[] = [
                    'id' => (int)($row['id'] ?? 0),
                    'content' => (string)($row['content'] ?? ''),
                    'status' => (string)($row['status'] ?? ''),
                    'kind' => (string)($row['kind'] ?? ''),
                    'confidence' => (float)($row['confidence'] ?? 0.0),
                    'score' => $score,
                    'embedding_model' => (string)($row['embedding_model'] ?? ''),
                ];
            }
            usort($rows, static function (array $a, array $b): int {
                $sa = (float)($a['score'] ?? 0.0);
                $sb = (float)($b['score'] ?? 0.0);
                if ($sa === $sb) {
                    return ((int)($b['id'] ?? 0)) <=> ((int)($a['id'] ?? 0));
                }
                return $sb <=> $sa;
            });
        }
        return array_slice($rows, 0, 12);
    }

    private function embeddingClient(int $userId = 0): ?ChatEmbeddingClient {
        $provider = method_exists($this->settingsRepo, 'getEmbeddingRuntimeProviderForUser') && $userId > 0
            ? $this->settingsRepo->getEmbeddingRuntimeProviderForUser($userId)
            : $this->settingsRepo->getEmbeddingRuntimeProvider();
        if ($provider === null) {
            $provider = $this->settingsRepo->getEmbeddingRuntimeProvider();
        }
        if ($provider === null) {
            return null;
        }
        $model = trim((string)(new ChatEmbeddingClient($provider))->getModel());
        if ($model === '') {
            return null;
        }
        return new ChatEmbeddingClient($provider);
    }

    private function embeddingModel(int $userId = 0): string {
        try {
            $provider = method_exists($this->settingsRepo, 'getEmbeddingRuntimeProviderForUser') && $userId > 0
                ? $this->settingsRepo->getEmbeddingRuntimeProviderForUser($userId)
                : $this->settingsRepo->getEmbeddingRuntimeProvider();
            if ($provider === null) {
                $provider = $this->settingsRepo->getEmbeddingRuntimeProvider();
            }
            if ($provider === null) {
                return '';
            }
            return (new ChatEmbeddingClient($provider))->getModel();
        } catch (Throwable $e) {
            return '';
        }
    }

    private function floatSetting(string $key, float $default): float {
        $settings = $this->settingsRepo->getAll(true);
        if (!array_key_exists($key, $settings)) {
            return $default;
        }
        return max(0.0, min(1.0, (float)$settings[$key]));
    }

    private function failed(string $code, string $message): array {
        return ['status' => 'failed', 'code' => $code, 'message' => $message, 'suggestion' => null, 'applied' => null, 'candidates' => []];
    }
}
