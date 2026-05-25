<?php

class ChatContextBuilder {
    private ChatMessageRepository $messageRepo;
    private ChatMemoryRepository $memoryRepo;
    private ?ChatMemoryV2Store $memoryV2Store;
    private ChatGlobalPromptRepository $globalPromptRepo;
    private ChatSettingsRepository $settingsRepo;
    private ?ChatSummaryChunkRepository $summaryChunkRepo;

    public function __construct(
        ChatMessageRepository $messageRepo,
        ChatMemoryRepository $memoryRepo,
        ChatGlobalPromptRepository $globalPromptRepo,
        ChatSettingsRepository $settingsRepo,
        ?ChatSummaryChunkRepository $summaryChunkRepo = null,
        ?ChatMemoryV2Store $memoryV2Store = null
    ) {
        $this->messageRepo = $messageRepo;
        $this->memoryRepo = $memoryRepo;
        $this->memoryV2Store = $memoryV2Store;
        $this->globalPromptRepo = $globalPromptRepo;
        $this->settingsRepo = $settingsRepo;
        $this->summaryChunkRepo = $summaryChunkRepo;
    }

    /**
     * @return array{messages:array, diagnostics:array, used_tokens:int, current_attachment_message_added:bool}
     */
    public function build(array $input): array {
        $conversationId = (int)($input['conversation_id'] ?? 0);
        $userId = (int)($input['user_id'] ?? 0);
        $conversation = is_array($input['conversation'] ?? null) ? $input['conversation'] : [];
        $provider = is_array($input['provider'] ?? null) ? $input['provider'] : [];
        $providerCaps = is_array($input['provider_caps'] ?? null) ? $input['provider_caps'] : [];
        $settings = is_array($input['settings'] ?? null) ? $input['settings'] : [];
        $chatCompletionImageMode = !empty($input['chat_completion_image_mode']);
        $requestNow = trim((string)($input['request_now'] ?? app_now()));
        $content = (string)($input['content'] ?? '');
        $mode = (string)($input['mode'] ?? 'send');
        $userMessage = is_array($input['user_message'] ?? null) ? $input['user_message'] : [];
        $assistantMessage = is_array($input['assistant_message'] ?? null) ? $input['assistant_message'] : [];
        $resolvedReferences = is_array($input['resolved_references'] ?? null) ? $input['resolved_references'] : [];
        $sanitizedAttachments = is_array($input['sanitized_attachments'] ?? null) ? $input['sanitized_attachments'] : [];
        $contextLimit = max(1, min(50, (int)($input['context_limit'] ?? ($settings['chat.recent_context_limit'] ?? 20))));
        $disableEmbeddingRetrieval = !empty($input['disable_embedding_retrieval']);

        $contextWindow = (int)($provider['context_window'] ?? 0);
        if ($contextWindow <= 0 && isset($providerCaps['limits']['context_window'])) {
            $contextWindow = (int)$providerCaps['limits']['context_window'];
        }
        $totalBudget = ChatTokenizer::inputBudget($contextWindow);
        $memoryBudgetRatio = 0.3;
        $recentBudgetRatio = 0.7;

        $messages = [];
        $usedTokens = 0;
        $diagnostics = [
            'request_time' => $requestNow,
            'context_window' => $contextWindow,
            'total_budget' => $totalBudget,
            'used_tokens_before_recent' => 0,
            'summary_context' => [
                'injected' => false,
                'tokens' => 0,
                'chunk_limit' => 0,
                'chunks_candidate_count' => 0,
                'chunks_injected' => 0,
                'chunks_skipped_covered' => 0,
            ],
            'recent_context' => [
                'limit' => $contextLimit,
                'candidate_count' => 0,
                'packed_count' => 0,
                'dropped_by_budget' => 0,
                'budget' => 0,
                'tokens' => 0,
            ],
            'global_prompt_context' => [
                'injected' => false,
                'injected_count' => 0,
                'skipped_reason' => $chatCompletionImageMode ? 'image_chat_mode' : '',
            ],
            'memory_context' => [
                'global_enabled' => !$chatCompletionImageMode && !empty($settings['chat.memory_enabled']),
                'conversation_enabled' => !$chatCompletionImageMode && !empty($conversation['memory_enabled']),
                'settings_memory_limit' => (int)($settings['chat.memory_limit'] ?? 20),
                'effective_memory_limit' => 0,
                'memory_budget' => 0,
                'selected_count' => 0,
                'packed_count' => 0,
                'dropped_by_budget' => 0,
                'injected' => false,
                'injected_count' => 0,
                'skipped_reason' => $chatCompletionImageMode ? 'image_chat_mode' : '',
            ],
        ];

        if (!$chatCompletionImageMode) {
            $global = $this->buildGlobalPromptContext($userId);
            $diagnostics['global_prompt_context'] = array_merge($diagnostics['global_prompt_context'], $global['diagnostics']);
            if ($global['text'] !== '') {
                $messages[] = ['role' => 'system', 'content' => $global['text']];
                $usedTokens += ChatTokenizer::estimate($global['text']) + 4;
            }
        }

        $systemPrompt = $chatCompletionImageMode ? '' : trim((string)($conversation['system_prompt'] ?? ''));
        if ($systemPrompt !== '') {
            $messages[] = ['role' => 'system', 'content' => $systemPrompt];
            $usedTokens += ChatTokenizer::estimate($systemPrompt) + 4;
        }
        if (!$chatCompletionImageMode) {
            $requestTimeText = ChatContextFormatter::requestTimeText($requestNow);
            $messages[] = ['role' => 'system', 'content' => $requestTimeText];
            $usedTokens += ChatTokenizer::estimate($requestTimeText) + 4;
        }

        if (!$chatCompletionImageMode && !empty($settings['chat.summary_enabled'])) {
            $summaryBlocks = [];
            $conversationSummary = trim((string)($conversation['summary'] ?? ''));
            if ($conversationSummary !== '') {
                $summaryBlocks[] = ChatContextFormatter::timedSummaryContext($conversationSummary, $conversation, $requestNow);
            }
            $chunkLimit = max(0, min(10, (int)($settings['chat.summary_chunk_context_limit'] ?? 3)));
            $diagnostics['summary_context']['chunk_limit'] = $chunkLimit;
            if ($chunkLimit > 0 && $this->summaryChunkRepo !== null) {
                $chunks = $this->summaryChunkRepo->listRecentForConversation($conversationId, $userId, $chunkLimit);
                $diagnostics['summary_context']['chunks_candidate_count'] = count($chunks);
                $chunkFilter = self::filterSummaryChunksForInjection($chunks, $conversation, $conversationSummary !== '');
                $chunkText = ChatContextFormatter::summaryChunksContext($chunkFilter['kept'], $requestNow);
                if ($chunkText !== '') {
                    $summaryBlocks[] = $chunkText;
                }
                $diagnostics['summary_context']['chunks_injected'] = count($chunkFilter['kept']);
                $diagnostics['summary_context']['chunks_skipped_covered'] = (int)$chunkFilter['skipped_covered'];
            }
            if (!empty($summaryBlocks)) {
                $summaryText = implode("\n\n", $summaryBlocks);
                $messages[] = ['role' => 'system', 'content' => $summaryText];
                $tokens = ChatTokenizer::estimate($summaryText) + 4;
                $usedTokens += $tokens;
                $diagnostics['summary_context']['injected'] = true;
                $diagnostics['summary_context']['tokens'] = $tokens;
            }
        }

        $remainingBudget = $totalBudget > 0 ? max(0, $totalBudget - $usedTokens) : 0;
        $memoryBudget = $remainingBudget > 0 ? (int)floor($remainingBudget * $memoryBudgetRatio) : 0;
        $recentBudget = $remainingBudget > 0 ? (int)floor($remainingBudget * $recentBudgetRatio) : 0;
        $diagnostics['memory_context']['memory_budget'] = $memoryBudget;
        $diagnostics['recent_context']['budget'] = $recentBudget;

        if (!$chatCompletionImageMode && !empty($settings['chat.memory_enabled']) && !empty($conversation['memory_enabled'])) {
            if ($totalBudget > 0 && $memoryBudget <= 0) {
                $diagnostics['memory_context']['skipped_reason'] = 'budget_exhausted';
            } else {
                $memory = $this->useMemoryV2($settings)
                    ? $this->buildMemoryV2Context($userId, $content, $settings, $memoryBudget, $requestNow, $disableEmbeddingRetrieval)
                    : $this->buildMemoryContext($userId, $content, $settings, $memoryBudget, $requestNow, $disableEmbeddingRetrieval);
                $diagnostics['memory_context'] = array_merge($diagnostics['memory_context'], $memory['diagnostics']);
                if ($memory['text'] !== '') {
                    $messages[] = ['role' => 'system', 'content' => $memory['text']];
                    $usedTokens += ChatTokenizer::estimate($memory['text']) + 4;
                }
            }
        } elseif ($diagnostics['memory_context']['skipped_reason'] === '') {
            $diagnostics['memory_context']['skipped_reason'] = empty($settings['chat.memory_enabled'])
                ? 'global_disabled'
                : 'conversation_disabled';
        }

        if (!empty($resolvedReferences['message_context'])) {
            $referenceText = "以下是用户本轮显式引用的历史消息，仅用于回答当前问题：\n" . implode("\n\n", $resolvedReferences['message_context']);
            $messages[] = ['role' => 'system', 'content' => $referenceText];
            $usedTokens += ChatTokenizer::estimate($referenceText) + 4;
        }
        if ($totalBudget > 0) {
            $recentBudget = min($recentBudget, max(0, $totalBudget - $usedTokens));
            $diagnostics['recent_context']['budget'] = $recentBudget;
        }

        $contextRows = $mode === 'regenerate'
            ? $this->messageRepo->listRecentForContextBeforeMessage($conversationId, $userId, (int)($assistantMessage['id'] ?? 0), $contextLimit)
            : $this->messageRepo->listRecentForContext($conversationId, $userId, $contextLimit);

        $textOnlyRows = [];
        $currentUserMessageId = isset($userMessage['id']) ? (int)$userMessage['id'] : 0;
        foreach ($contextRows as $message) {
            $role = (string)($message['role'] ?? '');
            $messageContent = trim((string)($message['content'] ?? ''));
            if (in_array($role, ['user', 'assistant'], true) && $messageContent !== '') {
                $messageTime = ChatContextTime::formatTimestampWithRelative((string)($message['created_at'] ?? ''), $requestNow);
                $textOnlyRows[] = [
                    'role' => $role,
                    'content' => ChatContextTime::prefixMessageTime($messageContent, $messageTime),
                    '_message_id' => (int)($message['id'] ?? 0),
                ];
            }
        }

        $modelAttachments = array_merge($sanitizedAttachments, $resolvedReferences['model_attachments'] ?? []);
        $currentAttachmentMessageAdded = false;
        $appendContextMessage = function (array $message) use (&$messages, $mode, $currentUserMessageId, $content, $modelAttachments, &$currentAttachmentMessageAdded, $userMessage, $requestNow): void {
            $messageId = (int)($message['_message_id'] ?? 0);
            if ($mode !== 'regenerate' && !empty($modelAttachments) && $currentUserMessageId > 0 && $messageId === $currentUserMessageId) {
                $currentTime = ChatContextTime::formatTimestampWithRelative((string)($userMessage['created_at'] ?? ''), $requestNow);
                $messages[] = self::buildMultimodalUserMessage(ChatContextTime::prefixMessageTime($content, $currentTime, '当前用户消息时间'), $modelAttachments);
                $currentAttachmentMessageAdded = true;
                return;
            }
            $messages[] = ['role' => (string)$message['role'], 'content' => (string)$message['content']];
        };

        $diagnostics['used_tokens_before_recent'] = $usedTokens;
        $diagnostics['recent_context']['candidate_count'] = count($textOnlyRows);
        if ($totalBudget > 0) {
            $packedRecent = $recentBudget > 0
                ? ChatTokenizer::packReverseByBudget($textOnlyRows, $recentBudget)
                : ['kept' => [], 'dropped' => count($textOnlyRows), 'used_tokens' => 0];
            if ($currentUserMessageId > 0 && !self::containsMessageId($packedRecent['kept'], $currentUserMessageId)) {
                foreach ($textOnlyRows as $message) {
                    if ((int)($message['_message_id'] ?? 0) === $currentUserMessageId) {
                        $packedRecent['kept'][] = $message;
                        $packedRecent['dropped'] = max(0, (int)($packedRecent['dropped'] ?? 0) - 1);
                        $packedRecent['used_tokens'] = (int)($packedRecent['used_tokens'] ?? 0) + ChatTokenizer::estimate((string)($message['content'] ?? '')) + 4;
                        $diagnostics['recent_context']['forced_current_message'] = true;
                        break;
                    }
                }
            }
            foreach ($packedRecent['kept'] as $message) {
                $appendContextMessage($message);
            }
            $diagnostics['recent_context']['packed_count'] = count($packedRecent['kept']);
            $diagnostics['recent_context']['dropped_by_budget'] = (int)($packedRecent['dropped'] ?? 0);
            $diagnostics['recent_context']['tokens'] = (int)($packedRecent['used_tokens'] ?? 0);
        } else {
            foreach ($textOnlyRows as $message) {
                $appendContextMessage($message);
            }
            $diagnostics['recent_context']['packed_count'] = count($textOnlyRows);
            $diagnostics['recent_context']['tokens'] = ChatTokenizer::estimateMessages($textOnlyRows);
        }

        if (!empty($modelAttachments) && $mode !== 'regenerate' && !$currentAttachmentMessageAdded) {
            $currentTime = ChatContextTime::formatTimestampWithRelative((string)($userMessage['created_at'] ?? ''), $requestNow);
            $messages[] = self::buildMultimodalUserMessage(ChatContextTime::prefixMessageTime($content, $currentTime, '当前用户消息时间'), $modelAttachments);
            $currentAttachmentMessageAdded = true;
        }

        return [
            'messages' => $messages,
            'diagnostics' => $diagnostics,
            'used_tokens' => $usedTokens,
            'current_attachment_message_added' => $currentAttachmentMessageAdded,
        ];
    }

    private static function containsMessageId(array $messages, int $messageId): bool {
        foreach ($messages as $message) {
            if (is_array($message) && (int)($message['_message_id'] ?? 0) === $messageId) {
                return true;
            }
        }
        return false;
    }

    private function buildGlobalPromptContext(int $userId): array {
        $diagnostics = ['injected' => false, 'injected_count' => 0, 'skipped_reason' => ''];
        try {
            $globalPrompts = $this->globalPromptRepo->listEnabledForContext($userId, 20);
            $globalPromptLines = [];
            foreach ($globalPrompts as $prompt) {
                $promptContent = trim((string)($prompt['content'] ?? ''));
                if ($promptContent === '') {
                    continue;
                }
                $promptTitle = trim((string)($prompt['title'] ?? ''));
                $globalPromptLines[] = $promptTitle !== ''
                    ? "【" . $promptTitle . "】\n" . $promptContent
                    : $promptContent;
            }
            if (empty($globalPromptLines)) {
                $diagnostics['skipped_reason'] = 'no_enabled_prompts';
                return ['text' => '', 'diagnostics' => $diagnostics];
            }
            $diagnostics['injected'] = true;
            $diagnostics['injected_count'] = count($globalPromptLines);
            return [
                'text' => "以下是当前登录用户设置的全局系统提示词。它们适用于该用户的每一次对话，并且优先于当前会话提示词执行：\n\n" . implode("\n\n---\n\n", $globalPromptLines),
                'diagnostics' => $diagnostics,
            ];
        } catch (Throwable $e) {
            $diagnostics['skipped_reason'] = 'exception';
            AppLogger::warning('CHAT_GLOBAL_PROMPT_CONTEXT_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
            return ['text' => '', 'diagnostics' => $diagnostics];
        }
    }

    private function buildMemoryContext(int $userId, string $content, array $settings, int $memoryBudget, string $requestNow, bool $disableEmbeddingRetrieval = false): array {
        $diagnostics = [
            'effective_memory_limit' => max(1, min(50, (int)($settings['chat.memory_limit'] ?? 20))),
            'selected_count' => 0,
            'packed_count' => 0,
            'dropped_by_budget' => 0,
            'injected' => false,
            'injected_count' => 0,
            'skipped_reason' => '',
        ];
        $selectionDiagnostics = [];
        $memories = $this->selectMemoriesForContext($userId, $diagnostics['effective_memory_limit'], $content, $settings, $requestNow, $selectionDiagnostics, $disableEmbeddingRetrieval);
        $diagnostics = array_merge($diagnostics, $selectionDiagnostics);
        $diagnostics['selected_count'] = count($memories);
        if (empty($memories)) {
            $diagnostics['skipped_reason'] = $diagnostics['fallback_reason'] ?? 'no_memories';
            return ['text' => '', 'diagnostics' => $diagnostics];
        }
        $memories = ChatContextFormatter::filterRenderableMemories($memories, $requestNow);
        $diagnostics['renderable_count'] = count($memories);
        if (empty($memories)) {
            $diagnostics['skipped_reason'] = 'no_renderable_memories';
            return ['text' => '', 'diagnostics' => $diagnostics];
        }
        $beforeCurrentMessageFilter = count($memories);
        $memories = ChatMemoryGovernance::filterMemoriesAgainstCurrentMessage($memories, $content, $requestNow);
        $diagnostics['dropped_by_current_message'] = $beforeCurrentMessageFilter - count($memories);
        if (empty($memories)) {
            $diagnostics['skipped_reason'] = 'current_message_supersedes_temporary_memories';
            return ['text' => '', 'diagnostics' => $diagnostics];
        }
        $packed = ChatTokenizer::packByBudget($memories, $memoryBudget);
        $diagnostics['packed_count'] = count($packed['kept']);
        $diagnostics['dropped_by_budget'] = (int)($packed['dropped'] ?? 0);
        $diagnostics['packed_tokens'] = (int)($packed['used_tokens'] ?? 0);
        $memoryText = ChatContextFormatter::memoryContext($packed['kept'], $requestNow);
        if ($memoryText === '') {
            $diagnostics['skipped_reason'] = 'budget_or_empty_content';
            return ['text' => '', 'diagnostics' => $diagnostics];
        }
        $diagnostics['injected'] = true;
        $diagnostics['injected_count'] = count($packed['kept']);
        return ['text' => $memoryText, 'diagnostics' => $diagnostics];
    }

    private function buildMemoryV2Context(int $userId, string $content, array $settings, int $memoryBudget, string $requestNow, bool $disableEmbeddingRetrieval = false): array {
        $diagnostics = [
            'version' => 'v2',
            'effective_memory_limit' => max(1, min(50, (int)($settings['chat.memory_limit'] ?? 20))),
            'selected_count' => 0,
            'packed_count' => 0,
            'dropped_by_budget' => 0,
            'injected' => false,
            'injected_count' => 0,
            'skipped_reason' => '',
        ];
        if (!$this->memoryV2Store) {
            $diagnostics['skipped_reason'] = 'v2_store_unavailable';
            return ['text' => '', 'diagnostics' => $diagnostics];
        }
        $selectionDiagnostics = [];
        $memories = $this->selectMemoryV2ForContext($userId, $diagnostics['effective_memory_limit'], $content, $settings, $selectionDiagnostics, $disableEmbeddingRetrieval);
        $diagnostics = array_merge($diagnostics, $selectionDiagnostics);
        $diagnostics['selected_count'] = count($memories);
        if (empty($memories)) {
            $diagnostics['skipped_reason'] = $diagnostics['fallback_reason'] ?? 'no_v2_memories';
            return ['text' => '', 'diagnostics' => $diagnostics];
        }
        $packed = ChatTokenizer::packByBudget($memories, $memoryBudget);
        $diagnostics['packed_count'] = count($packed['kept']);
        $diagnostics['dropped_by_budget'] = (int)($packed['dropped'] ?? 0);
        $diagnostics['packed_tokens'] = (int)($packed['used_tokens'] ?? 0);
        $memoryText = ChatContextFormatter::memoryV2Context($packed['kept'], $requestNow);
        if ($memoryText === '') {
            $diagnostics['skipped_reason'] = 'budget_or_empty_content';
            return ['text' => '', 'diagnostics' => $diagnostics];
        }
        $diagnostics['injected'] = true;
        $diagnostics['injected_count'] = count($packed['kept']);
        return ['text' => $memoryText, 'diagnostics' => $diagnostics];
    }

    private function selectMemoriesForContext(int $userId, int $limit, string $userQuery, array $settings, string $requestNow, array &$diagnostics = [], bool $disableEmbeddingRetrieval = false): array {
        $limit = max(1, min(50, $limit));
        $requestNow = ChatContextTime::normalizeTimestamp($requestNow);
        if ($requestNow === '') {
            $requestNow = app_now();
        }
        $diagnostics = [
            'retrieval' => 'fallback',
            'fallback_reason' => '',
            'embedding_model' => '',
            'embedding_top_k' => 0,
            'candidate_count' => 0,
            'scored_count' => 0,
            'vector_picked_count' => 0,
            'fallback_extra_count' => 0,
        ];
        $fallback = function (string $reason) use ($userId, $limit, $requestNow, &$diagnostics) {
            $diagnostics['retrieval'] = 'fallback';
            $diagnostics['fallback_reason'] = $reason;
            return $this->memoryRepo->listForContext($userId, $limit, $requestNow);
        };

        if ($disableEmbeddingRetrieval) {
            return $fallback('embedding_disabled_for_preview');
        }

        $userQuery = trim($userQuery);
        if ($userQuery === '' || function_exists('mb_strlen') && mb_strlen($userQuery, 'UTF-8') < 2) {
            return $fallback('empty_or_short_query');
        }

        try {
            $embedProvider = method_exists($this->settingsRepo, 'getEmbeddingRuntimeProviderForUser')
                ? $this->settingsRepo->getEmbeddingRuntimeProviderForUser($userId)
                : $this->settingsRepo->getEmbeddingRuntimeProvider();
            if ($embedProvider === null) {
                return $fallback('embedding_provider_unavailable');
            }
            $client = new ChatEmbeddingClient($embedProvider);
            $modelId = $client->getModel();
            if ($modelId === '') {
                return $fallback('embedding_model_empty');
            }
            $diagnostics['embedding_model'] = $modelId;

            $topK = max(1, min(50, (int)($settings['chat.embedding_top_k'] ?? 8)));
            $topK = min($topK, $limit);
            $diagnostics['embedding_top_k'] = $topK;

            $candidates = $this->memoryRepo->listForEmbeddingRetrieval($userId, $modelId, 200, $requestNow);
            $diagnostics['candidate_count'] = count($candidates);
            if (empty($candidates)) {
                return $fallback('no_embedding_candidates');
            }

            $queryText = function_exists('mb_substr')
                ? mb_substr($userQuery, 0, 4000, 'UTF-8')
                : substr($userQuery, 0, 4000);
            $queryResp = $client->embedOne($queryText);
            if (($queryResp['status'] ?? '') !== 'success' || empty($queryResp['vector'])) {
                return $fallback('query_embedding_failed');
            }
            $queryVec = $queryResp['vector'];
            $queryDim = (int)($queryResp['dim'] ?? count($queryVec));

            $scored = [];
            foreach ($candidates as $row) {
                $bytes = (string)($row['embedding'] ?? '');
                if ($bytes === '') continue;
                $rowDim = (int)($row['embedding_dim'] ?? 0);
                if ($rowDim > 0 && $rowDim !== $queryDim) continue;
                $vec = ChatEmbeddingClient::unpack($bytes);
                if (count($vec) !== $queryDim) continue;
                $cos = ChatEmbeddingClient::cosine($queryVec, $vec);
                if ($cos <= -1) continue;
                $weight = (int)($row['weight'] ?? 0);
                $weightBonus = $weight >= 10 ? 0.10 : ($weight >= 7 ? 0.05 : ($weight >= 3 ? 0.02 : 0.0));
                $scored[] = [
                    'id' => (int)$row['id'],
                    'content' => (string)$row['content'],
                    'category' => (string)($row['category'] ?? ''),
                    'memory_type' => (string)($row['memory_type'] ?? 'other'),
                    'subject_key' => (string)($row['subject_key'] ?? ''),
                    'stale_policy' => (string)($row['stale_policy'] ?? ''),
                    'observed_at' => (string)($row['observed_at'] ?? ''),
                    'superseded_by_id' => (int)($row['superseded_by_id'] ?? 0),
                    'superseded_at' => (string)($row['superseded_at'] ?? ''),
                    'confidence' => (float)($row['confidence'] ?? 0.7),
                    'expires_at' => (string)($row['expires_at'] ?? ''),
                    'weight' => $weight,
                    'governance_status' => (string)($row['governance_status'] ?? 'classified'),
                    'created_at' => (string)($row['created_at'] ?? ''),
                    'updated_at' => (string)($row['updated_at'] ?? ''),
                    'score' => $cos + $weightBonus,
                ];
            }
            $diagnostics['scored_count'] = count($scored);
            if (empty($scored)) {
                return $fallback('no_scored_candidates');
            }
            usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
            $picked = array_slice($scored, 0, $topK);
            $diagnostics['retrieval'] = 'embedding';
            $diagnostics['fallback_reason'] = '';
            $diagnostics['vector_picked_count'] = count($picked);

            if (count($picked) < $limit) {
                $pickedIds = array_flip(array_map(static fn($x) => $x['id'], $picked));
                $extras = $this->memoryRepo->listForContext($userId, $limit, $requestNow);
                foreach ($extras as $row) {
                    if (isset($pickedIds[(int)$row['id']])) continue;
                    $picked[] = $row;
                    $diagnostics['fallback_extra_count']++;
                    if (count($picked) >= $limit) break;
                }
            }
            return $picked;
        } catch (Throwable $e) {
            AppLogger::warning('CHAT_MEMORY_EMBED_RANK_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
            return $fallback('exception');
        }
    }

    private function selectMemoryV2ForContext(int $userId, int $limit, string $userQuery, array $settings, array &$diagnostics = [], bool $disableEmbeddingRetrieval = false): array {
        $limit = max(1, min(50, $limit));
        $diagnostics = [
            'retrieval' => 'v2_fallback',
            'fallback_reason' => '',
            'embedding_model' => '',
            'embedding_top_k' => 0,
            'candidate_count' => 0,
            'scored_count' => 0,
            'vector_picked_count' => 0,
            'fallback_extra_count' => 0,
        ];
        if (!$this->memoryV2Store) {
            $diagnostics['fallback_reason'] = 'v2_store_unavailable';
            return [];
        }
        $fallback = function (string $reason) use ($userId, $limit, &$diagnostics): array {
            $diagnostics['retrieval'] = 'v2_fallback';
            $diagnostics['fallback_reason'] = $reason;
            return $this->memoryV2Store ? $this->memoryV2Store->listForContext($userId, $limit) : [];
        };

        if ($disableEmbeddingRetrieval) {
            return $fallback('embedding_disabled_for_preview');
        }
        $userQuery = trim($userQuery);
        if ($userQuery === '' || (function_exists('mb_strlen') && mb_strlen($userQuery, 'UTF-8') < 2)) {
            return $fallback('empty_or_short_query');
        }

        try {
            $embedProvider = method_exists($this->settingsRepo, 'getEmbeddingRuntimeProviderForUser')
                ? $this->settingsRepo->getEmbeddingRuntimeProviderForUser($userId)
                : $this->settingsRepo->getEmbeddingRuntimeProvider();
            if ($embedProvider === null) {
                return $fallback('embedding_provider_unavailable');
            }
            $client = new ChatEmbeddingClient($embedProvider);
            $modelId = $client->getModel();
            if ($modelId === '') {
                return $fallback('embedding_model_empty');
            }
            $diagnostics['embedding_model'] = $modelId;
            $topK = max(1, min(50, (int)($settings['chat.embedding_top_k'] ?? 8)));
            $topK = min($topK, $limit);
            $diagnostics['embedding_top_k'] = $topK;

            $candidates = $this->memoryV2Store->listForEmbeddingRetrieval($userId, $modelId, 200);
            $diagnostics['candidate_count'] = count($candidates);
            if (empty($candidates)) {
                return $fallback('no_embedding_candidates');
            }
            $queryText = function_exists('mb_substr') ? mb_substr($userQuery, 0, 4000, 'UTF-8') : substr($userQuery, 0, 4000);
            $queryResp = $client->embedOne($queryText);
            if (($queryResp['status'] ?? '') !== 'success' || empty($queryResp['vector'])) {
                return $fallback('query_embedding_failed');
            }
            $queryVec = $queryResp['vector'];
            $queryDim = (int)($queryResp['dim'] ?? count($queryVec));
            $scored = [];
            foreach ($candidates as $row) {
                $bytes = (string)($row['embedding'] ?? '');
                if ($bytes === '') {
                    continue;
                }
                $rowDim = (int)($row['embedding_dim'] ?? 0);
                if ($rowDim > 0 && $rowDim !== $queryDim) {
                    continue;
                }
                $vec = ChatEmbeddingClient::unpack($bytes);
                if (count($vec) !== $queryDim) {
                    continue;
                }
                $cos = ChatEmbeddingClient::cosine($queryVec, $vec);
                if ($cos <= -1) {
                    continue;
                }
                $importance = (int)($row['importance'] ?? 0);
                $bonus = $importance >= 10 ? 0.10 : ($importance >= 7 ? 0.05 : ($importance >= 3 ? 0.02 : 0.0));
                $row['score'] = $cos + $bonus;
                $scored[] = $row;
            }
            $diagnostics['scored_count'] = count($scored);
            if (empty($scored)) {
                return $fallback('no_scored_candidates');
            }
            usort($scored, static fn($a, $b) => $b['score'] <=> $a['score']);
            $picked = array_slice($scored, 0, $topK);
            $diagnostics['retrieval'] = 'v2_embedding';
            $diagnostics['fallback_reason'] = '';
            $diagnostics['vector_picked_count'] = count($picked);

            if (count($picked) < $limit) {
                $pickedIds = array_flip(array_map(static fn(array $row): int => (int)$row['id'], $picked));
                foreach ($this->memoryV2Store->listForContext($userId, $limit) as $row) {
                    if (isset($pickedIds[(int)$row['id']])) {
                        continue;
                    }
                    $picked[] = $row;
                    $diagnostics['fallback_extra_count']++;
                    if (count($picked) >= $limit) {
                        break;
                    }
                }
            }
            return $picked;
        } catch (Throwable $e) {
            AppLogger::warning('CHAT_MEMORY_V2_EMBED_RANK_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
            return $fallback('exception');
        }
    }

    private function useMemoryV2(array $settings): bool {
        return !empty($settings['chat.memory_v2_enabled'])
            && !empty($settings['chat.memory_v2_read_enabled'])
            && $this->memoryV2Store !== null;
    }

    /**
     * @return array{kept:array<int,array>, skipped_covered:int}
     */
    private static function filterSummaryChunksForInjection(array $chunks, array $conversation, bool $hasRollingSummary): array {
        if (!$hasRollingSummary || empty($chunks)) {
            return ['kept' => $chunks, 'skipped_covered' => 0];
        }
        $summaryStart = self::timestampForCompare((string)($conversation['summary_covered_start_at'] ?? ''));
        $summaryEnd = self::timestampForCompare((string)($conversation['summary_covered_end_at'] ?? ''));
        if ($summaryEnd === null) {
            return ['kept' => $chunks, 'skipped_covered' => 0];
        }

        $kept = [];
        $skipped = 0;
        foreach ($chunks as $chunk) {
            if (!is_array($chunk)) {
                continue;
            }
            $chunkStart = self::timestampForCompare((string)($chunk['covered_start_at'] ?? ''));
            $chunkEnd = self::timestampForCompare((string)($chunk['covered_end_at'] ?? ''));
            if ($chunkEnd !== null
                && $chunkEnd <= $summaryEnd
                && ($summaryStart === null || ($chunkStart !== null && $chunkStart >= $summaryStart))) {
                $skipped++;
                continue;
            }
            $kept[] = $chunk;
        }

        return ['kept' => $kept, 'skipped_covered' => $skipped];
    }

    private static function timestampForCompare(string $timestamp): ?int {
        $timestamp = trim($timestamp);
        if ($timestamp === '') {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($timestamp, new DateTimeZone(ChatContextTime::TIMEZONE));
            return $dt->getTimestamp();
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function buildMultimodalUserMessage(string $userText, array $attachments): array {
        $images = [];
        $fileBlocks = [];
        foreach ($attachments as $att) {
            if (($att['kind'] ?? '') === 'image' && !empty($att['data_url'])) {
                $images[] = [
                    'type' => 'image_url',
                    'image_url' => ['url' => (string)$att['data_url']],
                ];
            } elseif (($att['kind'] ?? '') === 'file' && !empty($att['text_excerpt'])) {
                $fname = (string)($att['name'] ?? 'file');
                $fileBlocks[] = "### 📎 " . $fname . "\n```\n" . trim((string)$att['text_excerpt']) . "\n```";
            }
        }

        $textPart = trim($userText);
        if (!empty($fileBlocks)) {
            $combined = $textPart === '' ? '请参考以下文件回答。' : $textPart;
            $textPart = $combined . "\n\n## 用户上传的文件\n\n" . implode("\n\n", $fileBlocks);
        }
        if ($textPart === '' && !empty($images)) {
            $textPart = '请描述这些图片。';
        }

        $parts = [];
        if ($textPart !== '') {
            $parts[] = ['type' => 'text', 'text' => $textPart];
        }
        foreach ($images as $imgPart) {
            $parts[] = $imgPart;
        }
        return ['role' => 'user', 'content' => $parts];
    }
}
