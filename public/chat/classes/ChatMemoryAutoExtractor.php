<?php

/**
 * ChatMemoryAutoExtractor
 *
 * 「自动记忆」编排器（类 ChatGPT 跨会话长期记忆体验）：
 *   - 每次 assistant 完成后被 stream.php 调用
 *   - 用「累计 N 条新消息」作为触发器（默认 N=6，可在后台调）
 *   - 用 `chat_conversations.last_auto_memory_message_id` 做游标，永不重复扫
 *   - 复用现有 `ChatMemoryExtractor` 的提炼 prompt（已包含「只保留稳定信息」的策略）
 *   - Memory V2 开启时走语义审核：向量召回 -> 记忆模型裁决 -> 高置信自动应用 -> 歧义进后台待审核
 *   - Memory V1 兼容时复用 `ChatMemoryRepository::bulkCreate` 的 content hash 去重
 *   - 自动写入 embedding（如果配置了 embedding provider）
 *
 * 设计原则：
 *   - 任何错误永不抛出，仅 AppLogger::warning（不能拖垮主聊天流程）
 *   - 没有可用的「记忆专用提供商」时静默跳过（不偷扣默认 chat provider 的 quota）
 *   - 即使提炼 0 条，也把游标推到最新一条消息（避免下次重复扫同样的内容）
 *
 * 调用方：
 *   $auto = new ChatMemoryAutoExtractor($conversationRepo, $messageRepo, $memoryRepo, $settingsRepo);
 *   $auto->maybeExtract($conversationId, $userId, $settings);
 */
class ChatMemoryAutoExtractor
{
    private ChatConversationRepository $conversationRepo;
    private ChatMessageRepository $messageRepo;
    private ChatMemoryRepository $memoryRepo;
    private ChatSettingsRepository $settingsRepo;

    public function __construct(
        ChatConversationRepository $conversationRepo,
        ChatMessageRepository $messageRepo,
        ChatMemoryRepository $memoryRepo,
        ChatSettingsRepository $settingsRepo
    ) {
        $this->conversationRepo = $conversationRepo;
        $this->messageRepo = $messageRepo;
        $this->memoryRepo = $memoryRepo;
        $this->settingsRepo = $settingsRepo;
    }

    /**
     * 检查并执行自动提炼。如果不满足触发条件 / 未配置 / 失败 → 返回 null。
     * 否则返回 ['created'=>int, 'skipped'=>int, 'extracted'=>int, 'cursor'=>int, 'embedding'=>?array]
     */
    public function maybeExtract(int $conversationId, int $userId, array $settings): ?array
    {
        try {
            // 全局开关（默认开）
            if (empty($settings['chat.auto_memory_enabled'])) {
                return null;
            }
            // 长期记忆总开关关了（连手动记忆都不存）→ 自动记忆没意义
            if (empty($settings['chat.memory_enabled'])) {
                return null;
            }

            $conversation = $this->conversationRepo->findForUser($conversationId, $userId);
            if ($conversation === null) {
                return null;
            }
            // 会话级 memory_enabled 关了 → 跳过（用户主动选择不为这条会话产生记忆）
            if (empty($conversation['memory_enabled'])) {
                return null;
            }

            // 游标：上次扫到哪。第一次扫从摘要游标起步，避免一上线把整个老对话全跑一遍
            $cursor = (int)($conversation['last_auto_memory_message_id'] ?? 0);
            if ($cursor === 0) {
                $cursor = (int)($conversation['summary_message_id'] ?? 0);
            }

            $rows = $this->messageRepo->listCompletedForSummary($conversationId, $userId, $cursor, 200);
            $threshold = max(2, (int)($settings['chat.auto_memory_min_new_messages'] ?? 6));
            if (count($rows) < $threshold) {
                return null;
            }

            // 安静期检查：assistant 完成后必须等 N 秒才扫（默认 0=立即）
            $quietSec = max(0, (int)($settings['chat.auto_memory_quiet_seconds'] ?? 0));
            if ($quietSec > 0) {
                $lastRow = $rows[count($rows) - 1];
                $lastTs = strtotime((string)($lastRow['created_at'] ?? ''));
                if ($lastTs && (time() - $lastTs) < $quietSec) {
                    return null;
                }
            }

            // 拼对话文本（与 extract_conversation.php 一致的格式）
            $textParts = [];
            $maxId = 0;
            foreach ($rows as $row) {
                $maxId = max($maxId, (int)($row['id'] ?? 0));
                $role = (string)($row['role'] ?? '');
                if (!in_array($role, ['user', 'assistant'], true)) continue;
                $content = trim((string)($row['content'] ?? ''));
                if ($content === '') continue;
                $label = $role === 'user' ? '用户' : '助手';
                $createdAt = trim((string)($row['created_at'] ?? ''));
                $textParts[] = '[' . $label . ($createdAt !== '' ? ' @ ' . $createdAt : '') . '] ' . $content;
            }
            if (empty($textParts)) {
                // 全是 system / 空内容：把游标推过去就行
                if ($maxId > 0) {
                    $this->conversationRepo->updateLastAutoMemoryMessageId($conversationId, $userId, $maxId);
                }
                return null;
            }
            $text = implode("\n\n", $textParts);

            $provider = method_exists($this->settingsRepo, 'getMemoryRuntimeProviderForUser')
                ? $this->settingsRepo->getMemoryRuntimeProviderForUser($userId)
                : $this->settingsRepo->getMemoryRuntimeProvider();
            if ($provider === null) {
                AppLogger::warning('CHAT_AUTO_MEMORY_NO_PROVIDER', ['conversation_id' => $conversationId, 'user_id' => $userId]);
                return null;
            }

            $maxItems = max(1, min(20, (int)($settings['chat.auto_memory_max_items_per_run'] ?? 5)));
            $maxChars = ChatMemoryExtractor::clampMaxChars($settings['chat.memory_extractor_max_chars'] ?? ChatMemoryExtractor::DEFAULT_MAX_INPUT_CHARS);

            $client = new ChatAIClient($provider);
            $extractor = new ChatMemoryExtractor($client);
            $sourceLabel = '自动: 会话「' . trim((string)($conversation['title'] ?? '未命名')) . '」';
            $result = $extractor->extract($text, [
                'source_label' => $sourceLabel,
                'max_items' => $maxItems,
                'max_chars' => $maxChars,
                'infer_single_source_timestamp' => true,
                'allow_untimed_temporary_state' => true,
            ]);

            // 提炼失败 / 0 条：仍把游标推到 maxId，避免下次重复扫
            if (empty($result['items'])) {
                if ($maxId > 0) {
                    $this->conversationRepo->updateLastAutoMemoryMessageId($conversationId, $userId, $maxId);
                }
                if (!empty($result['error'])) {
                    AppLogger::warning('CHAT_AUTO_MEMORY_EXTRACT_EMPTY', [
                        'conversation_id' => $conversationId,
                        'user_id' => $userId,
                        'error' => (string)$result['error'],
                    ]);
                }
                return [
                    'created' => 0,
                    'skipped' => 0,
                    'extracted' => 0,
                    'cursor' => $maxId,
                    'embedding' => null,
                ];
            }

            if (!empty($settings['chat.memory_v2_enabled']) && !empty($settings['chat.memory_v2_write_enabled'])) {
                $v2Result = $this->reviewExtractedItemsWithV2(
                    $conversationId,
                    $userId,
                    $conversation,
                    $result['items'],
                    $settings,
                    $provider,
                    $maxId
                );
                if ($maxId > 0) {
                    $this->conversationRepo->updateLastAutoMemoryMessageId($conversationId, $userId, $maxId);
                }
                return $v2Result;
            }

            $origin = 'auto:conv-' . $conversationId;
            foreach ($result['items'] as &$item) {
                if (is_array($item)) {
                    $item['governance_status'] = 'provisional';
                    $item['governance_model'] = (string)($provider['model'] ?? '');
                }
            }
            unset($item);
            $bulk = $this->memoryRepo->bulkCreate($userId, $result['items'], $origin);

            // 自动给新建的记忆写 embedding（如果配置了 embedding provider）
            $embedding = null;
            try {
                $embedProvider = method_exists($this->settingsRepo, 'getEmbeddingRuntimeProviderForUser')
                    ? $this->settingsRepo->getEmbeddingRuntimeProviderForUser($userId)
                    : $this->settingsRepo->getEmbeddingRuntimeProvider();
                if ($embedProvider !== null && !empty($bulk['rows'])) {
                    $embedClient = new ChatEmbeddingClient($embedProvider);
                    $svc = new ChatMemoryEmbeddingService($this->memoryRepo, $embedClient);
                    $embedding = $svc->indexBatch($userId, $bulk['rows']);
                }
            } catch (Throwable $e) {
                AppLogger::warning('CHAT_AUTO_MEMORY_EMBED_FAILED', [
                    'message' => $e->getMessage(),
                    'conversation_id' => $conversationId,
                    'user_id' => $userId,
                ]);
            }

            // 推游标
            if ($maxId > 0) {
                $this->conversationRepo->updateLastAutoMemoryMessageId($conversationId, $userId, $maxId);
            }

            AppLogger::info('CHAT_AUTO_MEMORY_OK', [
                'conversation_id' => $conversationId,
                'user_id' => $userId,
                'created' => (int)$bulk['created'],
                'skipped' => (int)$bulk['skipped'],
                'cursor' => $maxId,
            ]);

            return [
                'created' => (int)$bulk['created'],
                'skipped' => (int)$bulk['skipped'],
                'extracted' => count($result['items']),
                'cursor' => $maxId,
                'embedding' => $embedding,
            ];
        } catch (Throwable $e) {
            AppLogger::warning('CHAT_AUTO_MEMORY_FAILED', [
                'message' => $e->getMessage(),
                'conversation_id' => $conversationId,
                'user_id' => $userId,
            ]);
            return null;
        }
    }

    private function reviewExtractedItemsWithV2(
        int $conversationId,
        int $userId,
        array $conversation,
        array $items,
        array $settings,
        array $provider,
        int $maxMessageId
    ): array {
        $memoryPdo = ChatMemoryV2Database::getInstance()->getPDO();
        $store = new ChatMemoryV2Store($memoryPdo);
        $suggestions = new ChatMemoryV2SuggestionRepository($memoryPdo);
        $changeLog = new ChatMemoryV2ChangeLogRepository($memoryPdo);
        $review = new ChatMemoryV2SemanticReviewService($store, $suggestions, $changeLog, $this->settingsRepo);
        $reviewed = 0;
        $applied = 0;
        $pendingReview = 0;
        $skipped = 0;
        $failed = 0;
        $details = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $content = trim((string)($item['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $memoryType = ChatContextFormatter::normalizeMemoryType((string)($item['memory_type'] ?? ''));
            if ($memoryType === 'temporary_state') {
                $skipped++;
                $details[] = ['status' => 'skipped', 'code' => 'TEMPORARY_STATE_SKIPPED', 'content' => $content];
                continue;
            }

            try {
                $reviewed++;
                $result = $review->review($userId, $content, [
                    'action' => 'create',
                    'kind' => $this->v2KindFromExtractedItem($item),
                    'confidence' => (float)($item['confidence'] ?? ($settings['chat.memory_v2_review_threshold'] ?? 0.5)),
                    'source' => 'auto_memory_v2',
                    'model' => (string)($provider['model'] ?? ''),
                    'reason' => trim((string)($item['governance_reason'] ?? '')) !== ''
                        ? trim((string)$item['governance_reason'])
                        : 'Automatically extracted from conversation and reviewed by Memory V2.',
                    'metadata' => [
                        'conversation_id' => $conversationId,
                        'conversation_title' => (string)($conversation['title'] ?? ''),
                        'max_message_id' => $maxMessageId,
                        'source' => 'auto_memory',
                        'extractor_model' => (string)($provider['model'] ?? ''),
                        'extracted_item' => $item,
                    ],
                ]);
                $apply = is_array($result['applied'] ?? null) ? $result['applied'] : [];
                $status = (string)($apply['status'] ?? 'pending_review');
                if ($status === 'applied') {
                    $applied++;
                } elseif ($status === 'skipped') {
                    $skipped++;
                } elseif ($status === 'pending_review') {
                    $pendingReview++;
                } else {
                    $failed++;
                }
                $details[] = [
                    'status' => $status,
                    'suggestion_id' => (int)(($result['suggestion']['id'] ?? 0)),
                    'memory_id' => (int)($apply['memory_id'] ?? 0),
                    'code' => (string)($apply['code'] ?? ''),
                    'content' => $content,
                ];
            } catch (Throwable $e) {
                $failed++;
                $details[] = ['status' => 'failed', 'code' => 'REVIEW_FAILED', 'message' => $e->getMessage(), 'content' => $content];
                AppLogger::warning('CHAT_AUTO_MEMORY_V2_REVIEW_ITEM_FAILED', [
                    'message' => $e->getMessage(),
                    'conversation_id' => $conversationId,
                    'user_id' => $userId,
                ]);
            }
        }

        AppLogger::info('CHAT_AUTO_MEMORY_V2_OK', [
            'conversation_id' => $conversationId,
            'user_id' => $userId,
            'reviewed' => $reviewed,
            'applied' => $applied,
            'pending_review' => $pendingReview,
            'skipped' => $skipped,
            'failed' => $failed,
            'cursor' => $maxMessageId,
        ]);

        return [
            'created' => $applied,
            'applied' => $applied,
            'pending_review' => $pendingReview,
            'skipped' => $skipped,
            'failed' => $failed,
            'extracted' => count($items),
            'reviewed' => $reviewed,
            'cursor' => $maxMessageId,
            'embedding' => null,
            'details' => array_slice($details, -20),
            'version' => 'v2',
        ];
    }

    private function v2KindFromExtractedItem(array $item): string {
        $memoryType = ChatContextFormatter::normalizeMemoryType((string)($item['memory_type'] ?? ''));
        if ($memoryType === 'stable_fact') {
            return 'fact';
        }
        return ChatMemoryV2Store::normalizeKind($memoryType);
    }
}
