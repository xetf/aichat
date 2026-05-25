<?php

class ChatSummaryService {
    private ChatConversationRepository $conversationRepo;
    private ChatMessageRepository $messageRepo;
    private ChatAIClient $client;
    private ?ChatSummaryChunkRepository $chunkRepo;

    public function __construct(ChatConversationRepository $conversationRepo, ChatMessageRepository $messageRepo, ChatAIClient $client, ?ChatSummaryChunkRepository $chunkRepo = null) {
        $this->conversationRepo = $conversationRepo;
        $this->messageRepo = $messageRepo;
        $this->client = $client;
        $this->chunkRepo = $chunkRepo;
    }

    public function maybeSummarize(int $conversationId, int $userId, array $settings): ?array {
        if (empty($settings['chat.summary_enabled'])) {
            return null;
        }

        $conversation = $this->conversationRepo->findForUser($conversationId, $userId);
        if ($conversation === null) {
            return null;
        }

        $contextLimit = max(1, min(50, (int)($settings['chat.recent_context_limit'] ?? 20)));
        $triggerCount = max($contextLimit + 1, (int)($settings['chat.summary_trigger_messages'] ?? 30));
        $triggerTokens = (int)($settings['chat.summary_trigger_tokens'] ?? 8000);
        $afterId = max(0, (int)($conversation['summary_message_id'] ?? 0));
        $rows = $this->messageRepo->listCompletedForSummary($conversationId, $userId, $afterId, 200);

        // 双触发条件：条数超阈值 OR token 总数超阈值
        $rowCount = count($rows);
        $tokenSum = 0;
        if ($triggerTokens > 0) {
            foreach ($rows as $row) {
                $tokenSum += ChatTokenizer::estimate((string)($row['content'] ?? ''));
                if ($tokenSum > $triggerTokens) break;
            }
        }
        $reachByCount = $rowCount > $triggerCount;
        $reachByTokens = $triggerTokens > 0 && $tokenSum > $triggerTokens;
        if (!$reachByCount && !$reachByTokens) {
            return null;
        }

        $summarizeCount = $rowCount - $contextLimit;
        if ($summarizeCount < 2) {
            return null;
        }
        $summarizeRows = array_slice($rows, 0, min($summarizeCount, 60));
        $lastRow = end($summarizeRows);
        $firstRow = reset($summarizeRows);
        if (!$lastRow || empty($lastRow['id'])) {
            return null;
        }

        $previousSummary = trim((string)($conversation['summary'] ?? ''));
        $coveredStartAt = trim((string)($conversation['summary_covered_start_at'] ?? ''));
        if ($coveredStartAt === '' && $previousSummary !== '') {
            $coveredStartAt = trim((string)($conversation['created_at'] ?? ''));
        }
        foreach ($summarizeRows as $row) {
            $createdAt = trim((string)($row['created_at'] ?? ''));
            if ($coveredStartAt === '' && $createdAt !== '') {
                $coveredStartAt = $createdAt;
                break;
            }
        }
        $coveredEndAt = trim((string)($lastRow['created_at'] ?? ''));

        $messages = [
            [
                'role' => 'system',
                'content' => '你是对话摘要器。请把已有摘要和新增对话合并为结构化、简洁、客观、可供后续继续对话使用的中文摘要。只保留用户目标、偏好、关键事实、重要约束、已完成事项和待办事项。不要加入业务提示词，不要编造。对所有可能随时间变化的内容（例如正在、刚才、今天、马上、在某地/在做某事、心情、临时计划、短期状态），必须改写为历史态，并尽量保留发生时间；不要把旧状态写成当前仍然成立。严格输出 JSON 对象，不要 markdown，不要解释文字。结构：{"rolling_summary":"合并后的完整结构化摘要","chunk_summary":"仅针对新增对话的结构化摘要分块"}',
            ],
            [
                'role' => 'user',
                'content' => $this->buildSummaryPrompt(
                    (string)($conversation['summary'] ?? ''),
                    $summarizeRows,
                    $coveredStartAt,
                    $coveredEndAt
                ),
            ],
        ];

        $result = $this->client->completeMessages($messages, [
            'temperature' => 0.2,
        ]);
        if (!is_array($result) || ($result['status'] ?? '') !== 'success') {
            return null;
        }

        $rawSummary = trim((string)($result['data'] ?? ''));
        $parsedSummary = $this->parseSummaryResult($rawSummary);
        $summary = trim((string)($parsedSummary['rolling_summary'] ?? ''));
        $chunkSummary = trim((string)($parsedSummary['chunk_summary'] ?? ''));
        if ($summary === '' && $rawSummary !== '') {
            $summary = $rawSummary;
        }
        if ($summary === '') {
            return null;
        }
        $summary = $this->guardHistoricalSummary($summary, $coveredStartAt, $coveredEndAt);
        if ($chunkSummary !== '') {
            $chunkSummary = $this->guardHistoricalSummary(
                $chunkSummary,
                trim((string)($firstRow['created_at'] ?? '')),
                $coveredEndAt
            );
        }

        if ($this->chunkRepo !== null && $firstRow && !empty($firstRow['id'])) {
            try {
                $this->chunkRepo->create(
                    $conversationId,
                    $userId,
                    (int)$firstRow['id'],
                    (int)$lastRow['id'],
                    trim((string)($firstRow['created_at'] ?? '')) !== '' ? trim((string)$firstRow['created_at']) : null,
                    $coveredEndAt !== '' ? $coveredEndAt : null,
                    $chunkSummary !== '' ? $chunkSummary : $this->buildFallbackChunkSummary($summarizeRows),
                    'structured-v1'
                );
            } catch (Throwable $e) {
                AppLogger::warning('CHAT_SUMMARY_CHUNK_FAILED', ['message' => $e->getMessage(), 'conversation_id' => $conversationId, 'user_id' => $userId]);
            }
        }

        return $this->conversationRepo->updateSummary(
            $conversationId,
            $userId,
            $summary,
            (int)$lastRow['id'],
            $coveredStartAt !== '' ? $coveredStartAt : null,
            $coveredEndAt !== '' ? $coveredEndAt : null
        );
    }

    private function buildSummaryPrompt(string $previousSummary, array $rows, string $coveredStartAt = '', string $coveredEndAt = ''): string {
        $parts = [];
        $previousSummary = ChatSummaryHistoryGuard::stripWrapper($previousSummary);
        $newStartAt = '';
        $newEndAt = '';
        $first = reset($rows);
        $last = end($rows);
        if (is_array($first)) {
            $newStartAt = ChatContextTime::normalizeTimestamp((string)($first['created_at'] ?? ''));
        }
        if (is_array($last)) {
            $newEndAt = ChatContextTime::normalizeTimestamp((string)($last['created_at'] ?? ''));
        }
        $parts[] = "摘要任务时间信息：\n"
            . "- 本次摘要生成时间：" . app_now() . "（" . ChatContextTime::TIMEZONE . "）\n"
            . "- 已有摘要覆盖：" . $this->formatPromptRange($coveredStartAt, $coveredEndAt) . "\n"
            . "- 本次新增对话覆盖：" . $this->formatPromptRange($newStartAt, $newEndAt);
        $parts[] = "已有摘要：\n" . ($previousSummary !== '' ? $previousSummary : '无');
        $parts[] = "摘要写法要求：\n- rolling_summary 必须是“已有摘要 + 新增对话”的合并结果。\n- chunk_summary 只总结本次新增对话，不要包含已有摘要里的旧内容。\n- rolling_summary 和 chunk_summary 都必须使用下面固定结构，可省略空栏目，但栏目名保持一致：\n[稳定事实]\n[用户偏好]\n[当前项目/任务]\n[已完成]\n[待办]\n[临时状态，需按时间判断]\n[不确定/需确认]\n- 用历史态描述已发生内容，不要使用会让读者误以为仍在当前发生的措辞。\n- 对时间敏感状态保留消息时间，例如“用户在 2026-05-20 14:30 提到正在上课”，不要写成“用户正在上课”。\n- 稳定偏好或长期事实可以保留为事实，但不要把短期状态当作长期事实。";
        $parts[] = '新增对话：';
        foreach ($rows as $row) {
            $role = (string)($row['role'] ?? '');
            $label = $role === 'user' ? '用户' : '助手';
            $content = trim((string)($row['content'] ?? ''));
            if ($content !== '') {
                $createdAt = trim((string)($row['created_at'] ?? ''));
                $timePrefix = $createdAt !== '' ? ' @ ' . $createdAt : '';
                $parts[] = '[' . $label . $timePrefix . '] ' . $content;
            }
        }
        return implode("\n\n", $parts);
    }

    private function parseSummaryResult(string $raw): array {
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
        if (!is_array($decoded)) {
            return [];
        }
        return [
            'rolling_summary' => trim((string)($decoded['rolling_summary'] ?? '')),
            'chunk_summary' => trim((string)($decoded['chunk_summary'] ?? '')),
        ];
    }

    private function guardHistoricalSummary(string $summary, string $coveredStartAt = '', string $coveredEndAt = ''): string {
        return ChatSummaryHistoryGuard::guard($summary, $coveredStartAt, $coveredEndAt);
    }

    private function formatPromptRange(string $startAt = '', string $endAt = ''): string {
        $start = ChatContextTime::normalizeTimestamp($startAt);
        $end = ChatContextTime::normalizeTimestamp($endAt);
        if ($start !== '' && $end !== '') {
            return $start . ' 至 ' . $end;
        }
        if ($end !== '') {
            return '截至 ' . $end;
        }
        return '未知';
    }

    private function buildFallbackChunkSummary(array $rows): string {
        $parts = [];
        $parts[] = '[本分块原始覆盖范围]';
        $first = reset($rows);
        $last = end($rows);
        $start = is_array($first) ? trim((string)($first['created_at'] ?? '')) : '';
        $end = is_array($last) ? trim((string)($last['created_at'] ?? '')) : '';
        if ($start !== '' || $end !== '') {
            $parts[] = '- ' . ($start !== '' ? $start : '未知') . ' 至 ' . ($end !== '' ? $end : '未知');
        }
        $parts[] = '[分块内容]';
        foreach ($rows as $row) {
            $role = (string)($row['role'] ?? '');
            $label = $role === 'user' ? '用户' : '助手';
            $createdAt = trim((string)($row['created_at'] ?? ''));
            $content = trim((string)($row['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            if (function_exists('mb_substr')) {
                $content = mb_substr($content, 0, 260, 'UTF-8');
            } else {
                $content = substr($content, 0, 780);
            }
            $parts[] = '- [' . $label . ($createdAt !== '' ? ' @ ' . $createdAt : '') . '] ' . $content;
            if (count($parts) >= 18) {
                $parts[] = '- ...';
                break;
            }
        }
        return implode("\n", $parts);
    }
}
