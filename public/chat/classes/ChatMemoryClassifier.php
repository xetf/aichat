<?php

class ChatMemoryClassifier {
    private ChatAIClient $client;

    public function __construct(ChatAIClient $client) {
        $this->client = $client;
    }

    /**
     * @param array<int,array<string,mixed>> $memories
     * @return array{items:array<int,array<string,mixed>>, raw:string, error?:string}
     */
    public function classify(array $memories, array $options = []): array {
        $payload = [];
        foreach ($memories as $memory) {
            if (!is_array($memory)) {
                continue;
            }
            $id = (int)($memory['id'] ?? 0);
            $content = trim((string)($memory['content'] ?? ''));
            if ($id <= 0 || $content === '') {
                continue;
            }
            $payload[] = [
                'id' => $id,
                'content' => $content,
                'category' => (string)($memory['category'] ?? ''),
                'memory_type' => (string)($memory['memory_type'] ?? ''),
                'subject_key' => (string)($memory['subject_key'] ?? ''),
                'stale_policy' => (string)($memory['stale_policy'] ?? ''),
                'observed_at' => (string)($memory['observed_at'] ?? ''),
                'confidence' => (float)($memory['confidence'] ?? 0.7),
                'expires_at' => (string)($memory['expires_at'] ?? ''),
                'origin' => (string)($memory['origin'] ?? ''),
                'created_at' => (string)($memory['created_at'] ?? ''),
                'updated_at' => (string)($memory['updated_at'] ?? ''),
            ];
        }
        if (empty($payload)) {
            return ['items' => [], 'raw' => '', 'error' => '没有可治理的记忆'];
        }

        $maxItems = max(count($payload), (int)($options['max_items'] ?? (count($payload) * 3)));
        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($maxItems)],
            ['role' => 'user', 'content' => $this->buildUserPrompt($payload)],
        ];
        $result = $this->client->completeMessages($messages, [
            'temperature' => 0.1,
            'timeout_seconds' => 300,
            'disable_reasoning' => true,
            'call_purpose' => 'memory_governance_classify',
        ]);
        if (!is_array($result) || ($result['status'] ?? '') !== 'success') {
            return [
                'items' => [],
                'raw' => '',
                'error' => is_array($result) ? (string)($result['message'] ?? '记忆治理模型调用失败') : '记忆治理模型调用失败',
            ];
        }

        $raw = trim((string)($result['data'] ?? ''));
        $items = $this->parseItems($raw, $payload, $maxItems);
        return [
            'items' => $items,
            'raw' => $raw,
            'provider' => $result['provider'] ?? null,
        ];
    }

    private function systemPrompt(int $maxItems): string {
        return implode("\n", [
            '你是长期记忆治理分类器。你会收到一组已经入库的用户记忆，请重新拆分、分类并给出理由。',
            '目标：让记忆更适合后续上下文注入，少误判临时状态，保留项目事实、长期偏好和长期指令。',
            '',
            '你必须做：',
            '1. 对每条输入记忆独立判断，可以保留为一条，也可以拆成多条原子记忆。',
            '2. 如果输入包含多个事实，请拆分；如果只是重复/无价值/明显过期噪声，可以 action=disable。',
            '3. 给每个输出项选择 memory_type：stable_fact / preference / project / temporary_state / instruction / other。',
            '4. 给 subject_key，只能从白名单选择或留空：current_activity / mood / location / availability / schedule / preference.answer_style。',
            '5. 给 stale_policy，只能从白名单选择：stable / manual / explicit / ttl_4h / ttl_6h / ttl_24h / end_of_day / end_of_tomorrow / schedule_window。',
            '6. 给 confidence，范围 0-1；低于 0.55 的内容通常应 action=disable。',
            '7. 给 reason：一句中文说明为什么这样分类。',
            '8. 给 evidence：引用输入记忆中的短证据，不要编造。',
            '',
            '分类原则：',
            '- 项目技术栈、项目事实、长期目标、长期限制通常是 project 或 stable_fact，不要判成 temporary_state。',
            '- 用户明确长期希望你遵守的要求是 instruction。',
            '- 回答风格、语言偏好、格式偏好是 preference，subject_key 可用 preference.answer_style。',
            '- 正在、刚才、今天心情、位置、有空没空、正在上课/开会等当前场景才是 temporary_state。',
            '- temporary_state 必须尽量给 observed_at 和 expires_at；没有可靠时间也可以保留为空，但 reason 中说明不确定。',
            '- action=update 表示更新原记忆；action=split 表示从原记忆拆出的新增条目；action=disable 表示原记忆不宜继续注入。',
            '',
            '严格输出 JSON 数组，不要 markdown，不要解释文字。最多输出 ' . $maxItems . ' 个元素。',
            '每个元素结构：',
            '{"source_id":123,"action":"update|split|disable","content":"...","category":"...","memory_type":"project","subject_key":"","stale_policy":"stable","observed_at":null,"confidence":0.8,"expires_at":null,"enabled":true,"reason":"...","evidence":"..."}',
        ]);
    }

    private function buildUserPrompt(array $payload): string {
        return "请治理下面这些旧记忆：\n" . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<int,array<string,mixed>> $source
     * @return array<int,array<string,mixed>>
     */
    private function parseItems(string $raw, array $source, int $maxItems): array {
        $candidate = $this->extractJsonArray($raw);
        if ($candidate === '') {
            return [];
        }
        $decoded = json_decode($candidate, true);
        if (!is_array($decoded)) {
            return [];
        }

        $sourceIds = [];
        foreach ($source as $row) {
            $sourceIds[(int)$row['id']] = true;
        }

        $items = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sourceId = (int)($row['source_id'] ?? $row['id'] ?? 0);
            if ($sourceId <= 0 || !isset($sourceIds[$sourceId])) {
                continue;
            }
            $action = strtolower(trim((string)($row['action'] ?? 'update')));
            if (!in_array($action, ['update', 'split', 'disable'], true)) {
                $action = 'update';
            }
            $content = ChatMemoryRepository::normalizeGovernanceText((string)($row['content'] ?? ''), 4000);
            if ($content === '' && $action !== 'disable') {
                continue;
            }
            $memoryType = ChatContextFormatter::normalizeMemoryType((string)($row['memory_type'] ?? ''));
            $subjectKey = ChatMemoryGovernance::normalizeSubjectKey((string)($row['subject_key'] ?? ''));
            $stalePolicy = ChatMemoryGovernance::normalizeStalePolicy((string)($row['stale_policy'] ?? ''));
            $observedAt = ChatContextTime::normalizeTimestamp((string)($row['observed_at'] ?? ''));
            $expiresAt = ChatContextTime::normalizeTimestamp((string)($row['expires_at'] ?? ''));
            $confidence = is_numeric($row['confidence'] ?? null) ? max(0.0, min(1.0, (float)$row['confidence'])) : 0.7;
            $enabled = array_key_exists('enabled', $row) ? !empty($row['enabled']) : ($action !== 'disable' && $confidence >= ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE);
            $category = ChatMemoryRepository::normalizeGovernanceText((string)($row['category'] ?? ''), 32);
            $reason = ChatMemoryRepository::normalizeGovernanceText((string)($row['reason'] ?? ''), 600);
            $evidence = ChatMemoryRepository::normalizeGovernanceText((string)($row['evidence'] ?? ''), 800);

            if ($memoryType === 'other') {
                $inferred = ChatContextFormatter::inferMemoryType($content, $category);
                $memoryType = $inferred !== '' ? $inferred : 'other';
            }
            if ($subjectKey === '') {
                $subjectKey = ChatMemoryGovernance::inferSubjectKey($content, $category, $memoryType);
            }
            if ($stalePolicy === '') {
                $expiry = ChatMemoryGovernance::resolveExpiry($memoryType, $subjectKey, $content, $category, $expiresAt, $observedAt);
                $stalePolicy = (string)($expiry['stale_policy'] ?? 'stable');
                if ($expiresAt === '') {
                    $expiresAt = ChatContextTime::normalizeTimestamp((string)($expiry['expires_at'] ?? ''));
                }
            }

            $items[] = [
                'source_id' => $sourceId,
                'action' => $action,
                'content' => $content,
                'category' => $category,
                'memory_type' => $memoryType,
                'subject_key' => $subjectKey,
                'stale_policy' => $stalePolicy,
                'observed_at' => $observedAt !== '' ? $observedAt : null,
                'confidence' => $confidence,
                'expires_at' => $expiresAt !== '' ? $expiresAt : null,
                'enabled' => $enabled,
                'reason' => $reason,
                'evidence' => $evidence,
            ];
            if (count($items) >= $maxItems) {
                break;
            }
        }
        return $items;
    }

    private function extractJsonArray(string $raw): string {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $raw, $m)) {
            $raw = trim($m[1]);
        }
        if ($raw !== '' && $raw[0] === '[') {
            return $raw;
        }
        $start = strpos($raw, '[');
        $end = strrpos($raw, ']');
        if ($start !== false && $end !== false && $end > $start) {
            return substr($raw, $start, $end - $start + 1);
        }
        return '';
    }
}
