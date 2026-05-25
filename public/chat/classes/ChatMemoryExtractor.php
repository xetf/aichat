<?php

/**
 * ChatMemoryExtractor
 *
 * 把任意一段长文本（外部 AI 导出的 md / 纯文本对话 / 用户笔记）调记忆专用 LLM
 * 提炼成结构化 "长期记忆" 条目数组。
 *
 * 用法：
 *   $extractor = new ChatMemoryExtractor($client);
 *   $result = $extractor->extract($text, [
 *       'source_label' => 'chatgpt-export-2024.md',
 *       'max_items' => 50,
 *   ]);
 *   // $result = ['items' => [...], 'raw' => '...', 'truncated' => false]
 *
 * 模型只输出 JSON 数组，每条 1-3 句，附 category / memory_type / confidence / expires_at。
 * 解析失败时降级提取出能识别到的 JSON 子串；都失败则 items 为空数组。
 */
class ChatMemoryExtractor {
    private ChatAIClient $client;

    /** 默认单次发给模型的最大字符数（粗保护，避免炸 context） */
    public const DEFAULT_MAX_INPUT_CHARS = 200000;

    /** 任何调用方都不能超过的硬上限（200 万字 ≈ 200 万 token；中文 1 字≈1 token） */
    public const ABSOLUTE_MAX_INPUT_CHARS = 2000000;

    /** 兼容旧调用方：保留常量名作为「默认值」别名 */
    public const MAX_INPUT_CHARS = self::DEFAULT_MAX_INPUT_CHARS;

    public function __construct(ChatAIClient $client) {
        $this->client = $client;
    }

    /**
     * 把任意来源（settings / 调用参数）的 max_chars 钳到合法范围。
     * 范围 [50000, ABSOLUTE_MAX_INPUT_CHARS]；非法时回退默认值。
     */
    public static function clampMaxChars($value): int {
        $n = (int)$value;
        if ($n <= 0) {
            return self::DEFAULT_MAX_INPUT_CHARS;
        }
        if ($n < 50000) {
            return 50000;
        }
        if ($n > self::ABSOLUTE_MAX_INPUT_CHARS) {
            return self::ABSOLUTE_MAX_INPUT_CHARS;
        }
        return $n;
    }

    /**
     * @param string $text     原始文本（已是 UTF-8 纯文本）
     * @param array  $options  source_label: 文件名 / 来源；max_items: 期望条数上限（10-100）
     * @return array{items: array<int, array{content:string, category:string, memory_type:string, subject_key:string, stale_policy:string, observed_at:?string, confidence:float, expires_at:?string, governance_reason?:string, governance_evidence?:string}>, truncated: bool, raw: string, error?: string}
     */
    public function extract(string $text, array $options = []): array {
        $text = trim($text);
        if ($text === '') {
            return ['items' => [], 'truncated' => false, 'raw' => '', 'error' => '导入内容为空'];
        }

        $maxItems = isset($options['max_items']) ? max(5, min(100, (int)$options['max_items'])) : 50;
        $sourceLabel = trim((string)($options['source_label'] ?? ''));
        $inferSingleTimestamp = !empty($options['infer_single_source_timestamp']);
        $allowUntimedTemporary = !empty($options['allow_untimed_temporary_state']);
        // 后台可配：每次喂给模型的最大字符数。调用方传 max_chars 优先，否则取默认。
        $maxChars = self::clampMaxChars($options['max_chars'] ?? self::DEFAULT_MAX_INPUT_CHARS);

        $truncated = false;
        $charLength = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($charLength > $maxChars) {
            $text = function_exists('mb_substr')
                ? mb_substr($text, 0, $maxChars, 'UTF-8')
                : substr($text, 0, $maxChars);
            $truncated = true;
        }

        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->buildUserPrompt($text, $sourceLabel, $maxItems)],
        ];

        // 输入越长，模型 thinking 越久。粗略放宽超时：每 100k 字加 60s，封顶 30 分钟。
        $callOptions = ['temperature' => 0.2];
        $effectiveLen = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($effectiveLen > self::DEFAULT_MAX_INPUT_CHARS) {
            $extraSeconds = (int)ceil(($effectiveLen - self::DEFAULT_MAX_INPUT_CHARS) / 100000) * 60;
            $callOptions['timeout_seconds'] = min(1800, 120 + $extraSeconds);
        }

        $result = $this->client->completeMessages($messages, $callOptions);
        if (!is_array($result) || ($result['status'] ?? '') !== 'success') {
            $message = is_array($result) ? (string)($result['message'] ?? '记忆提取失败') : '记忆提取失败';
            return ['items' => [], 'truncated' => $truncated, 'raw' => '', 'error' => $message, 'max_chars' => $maxChars, 'input_chars' => $effectiveLen];
        }

        $raw = (string)($result['data'] ?? '');
        $items = $this->parseItems($raw, $maxItems, $inferSingleTimestamp ? $text : '', $allowUntimedTemporary);
        return ['items' => $items, 'truncated' => $truncated, 'raw' => $raw, 'max_chars' => $maxChars, 'input_chars' => $effectiveLen];
    }

    private function systemPrompt(): string {
        return implode("\n", [
            '你是一名资深"长期记忆"提炼师。我会给你一段从其他 AI 平台导出的对话或笔记。',
            '请从中提取出适合作为"用户长期记忆"的稳定、可复用条目，便于后续 AI 助手了解用户。',
            '',
            '提取规则：',
            '1. 每条记忆 1-3 句话，使用第三人称陈述事实，例：「用户偏好简洁直接的回复风格」',
            '2. 只提取稳定信息：用户偏好、人物关系、重要项目、技术栈、长期目标、关键限制；',
            '   不要提取一次性问题、临时情绪、具体日期事件、随机闲聊。',
            '3. 不要复述对话原文，不要包含时间戳、消息 id、来源链接。',
            '4. 同一类信息合并到一条，不要拆碎。',
            '5. 给每条打 category（用户偏好 / 人物 / 项目 / 技术 / 目标 / 其他）。',
            '6. 给每条打 memory_type，只能是 stable_fact / preference / project / temporary_state / instruction / other。',
            '   - stable_fact：长期稳定事实，例如用户设备、身份、长期环境。',
            '   - preference：长期偏好，例如回复风格、语言偏好。',
            '   - project：项目、长期任务、代码库背景。',
            '   - temporary_state：临时状态，例如今天心情、正在上课、刚才的安排。',
            '   - instruction：用户明确希望长期遵守的指令。',
            '7. 给 confidence，范围 0-1；不确定则 0.5-0.7。',
            '8. temporary_state 必须给 expires_at（上海时区，YYYY-MM-DD HH:mm:ss）；通常 12-48 小时后过期。其他类型 expires_at 为 null。',
            '9. subject_key 只允许从以下白名单选择，无法确定就用空字符串：current_activity / mood / location / availability / schedule / preference.answer_style。',
            '10. stale_policy 只允许从以下白名单选择：stable / explicit / ttl_4h / ttl_6h / ttl_24h / end_of_day / end_of_tomorrow / schedule_window。',
            '11. 如果素材行带有时间，例如 [用户 @ 2026-05-20 14:30:00]，与该记忆相关时请写入 observed_at；不要把很久以前说的临时状态当作新状态。',
            '12. 给 governance_reason：一句中文说明为什么这条适合这样分类；给 governance_evidence：引用素材中的短证据，不要编造。',
            '13. 严格输出 JSON 数组，不要任何前后说明文字、不要 markdown code fence。',
            '   每个元素结构：{"content":"...", "category":"...", "memory_type":"preference", "subject_key":"preference.answer_style", "stale_policy":"stable", "observed_at":null, "confidence":0.8, "expires_at":null, "governance_reason":"...", "governance_evidence":"..."}',
            '14. 如果完全没有可记忆点，输出空数组 []。',
        ]);
    }

    private function buildUserPrompt(string $text, string $sourceLabel, int $maxItems): string {
        $header = '【素材来源】' . ($sourceLabel !== '' ? $sourceLabel : '未知');
        $constraint = '【条数上限】最多 ' . $maxItems . ' 条，按重要性排序，不够就少给。';
        $body = '【素材正文】' . "\n" . $text;
        return implode("\n\n", [$header, $constraint, $body]);
    }

    /**
     * 把模型输出解析成 items。健壮处理：
     *  - 原样是 JSON 数组
     *  - 包了 ```json ... ``` 代码围栏
     *  - 模型啰嗦了一段说明再给数组：截取第一个 [ 到最后一个 ] 之间
     */
    private function parseItems(string $raw, int $maxItems, string $sourceText = '', bool $allowUntimedTemporary = false): array {
        $candidate = $this->extractJsonArray($raw);
        if ($candidate === '') {
            return [];
        }
        $decoded = json_decode($candidate, true);
        if (!is_array($decoded)) {
            return [];
        }
        $items = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) continue;
            $content = trim((string)($row['content'] ?? ''));
            if ($content === '') continue;
            $category = trim((string)($row['category'] ?? ''));
            $memoryType = ChatContextFormatter::normalizeMemoryType((string)($row['memory_type'] ?? ''));
            if ($memoryType === 'other') {
                $memoryType = ChatContextFormatter::inferMemoryType($content, $category);
            }
            $subjectKey = ChatMemoryGovernance::normalizeSubjectKey((string)($row['subject_key'] ?? ''));
            if ($subjectKey === '') {
                $subjectKey = ChatMemoryGovernance::inferSubjectKey($content, $category, $memoryType);
            }
            if (ChatMemoryGovernance::shouldTreatAsTemporary($content, $category, $memoryType, $subjectKey)) {
                $memoryType = 'temporary_state';
            }
            $observedAt = isset($row['observed_at']) ? ChatContextTime::normalizeTimestamp((string)$row['observed_at']) : '';
            if ($observedAt === '') {
                $observedAt = $this->inferSingleSourceTimestamp($sourceText);
            }
            $rawConfidence = $row['confidence'] ?? 0.7;
            $confidence = is_numeric($rawConfidence) ? max(0.0, min(1.0, (float)$rawConfidence)) : 0.7;
            if ($confidence < ChatMemoryGovernance::MIN_CONTEXT_CONFIDENCE) {
                continue;
            }
            $stalePolicy = ChatMemoryGovernance::normalizeStalePolicy((string)($row['stale_policy'] ?? ''));
            $expiresAt = isset($row['expires_at']) ? ChatContextTime::normalizeTimestamp((string)$row['expires_at']) : '';
            if (!$allowUntimedTemporary && $memoryType === 'temporary_state' && $expiresAt === '' && $observedAt === '') {
                continue;
            }
            if ($expiresAt === '' && $memoryType === 'temporary_state') {
                $expiry = ChatMemoryGovernance::resolveExpiry($memoryType, $subjectKey, $content, $category, null, $observedAt);
                $expiresAt = $expiry['expires_at'] ?? '';
                if ($stalePolicy === '') {
                    $stalePolicy = (string)($expiry['stale_policy'] ?? '');
                }
            } elseif ($stalePolicy === '') {
                $expiry = ChatMemoryGovernance::resolveExpiry($memoryType, $subjectKey, $content, $category, $expiresAt, $observedAt);
                $stalePolicy = (string)($expiry['stale_policy'] ?? '');
            }
            $items[] = [
                'content' => $content,
                'category' => $category,
                'memory_type' => $memoryType,
                'subject_key' => $subjectKey,
                'stale_policy' => $stalePolicy,
                'observed_at' => $observedAt !== '' ? $observedAt : null,
                'confidence' => $confidence,
                'expires_at' => $expiresAt !== '' ? $expiresAt : null,
                'governance_reason' => ChatMemoryRepository::normalizeGovernanceText((string)($row['governance_reason'] ?? $row['reason'] ?? ''), 600),
                'governance_evidence' => ChatMemoryRepository::normalizeGovernanceText((string)($row['governance_evidence'] ?? $row['evidence'] ?? ''), 800),
            ];
            if (count($items) >= $maxItems) {
                break;
            }
        }
        return $items;
    }

    private function inferSingleSourceTimestamp(string $sourceText): string {
        if ($sourceText === '') {
            return '';
        }
        if (!preg_match_all('/@\s*(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?)/u', $sourceText, $matches)) {
            return '';
        }
        $seen = [];
        foreach ($matches[1] as $raw) {
            $normalized = ChatContextTime::normalizeTimestamp((string)$raw);
            if ($normalized !== '') {
                $seen[$normalized] = true;
            }
        }
        if (count($seen) !== 1) {
            return '';
        }
        return (string)array_key_first($seen);
    }

    private function extractJsonArray(string $raw): string {
        $raw = trim($raw);
        if ($raw === '') return '';

        // 去掉 ```json ... ``` / ``` ... ``` 代码围栏
        if (preg_match('/^```(?:json)?\s*([\s\S]*?)\s*```$/i', $raw, $m)) {
            $raw = trim($m[1]);
        }

        // 直接是 JSON 数组
        if (strlen($raw) > 0 && $raw[0] === '[') {
            return $raw;
        }

        // 模型啰嗦：截取最外层 [...]
        $start = strpos($raw, '[');
        $end = strrpos($raw, ']');
        if ($start !== false && $end !== false && $end > $start) {
            return substr($raw, $start, $end - $start + 1);
        }
        return '';
    }
}
