<?php

class ChatContextFormatter {
    public static function requestTimeText(string $requestNow): string {
        return "当前请求时间：{$requestNow}（" . ChatContextTime::TIMEZONE . "）。\n请使用这个时间判断历史摘要、长期记忆、引用消息和近期消息中的临时状态是否仍可能成立；不要把明显过期的“正在、刚才、今天、马上、在某地/在做某事、心情、临时计划”等旧状态默认当成当前事实。";
    }

    public static function timedSummaryContext(string $summary, array $conversation, string $requestNow = ''): string {
        $rangeStart = ChatContextTime::formatTimestampWithRelative((string)($conversation['summary_covered_start_at'] ?? ''), $requestNow);
        $rangeEnd = ChatContextTime::formatTimestampWithRelative((string)($conversation['summary_covered_end_at'] ?? ''), $requestNow);
        $generatedAt = ChatContextTime::formatTimestampWithRelative((string)($conversation['summary_updated_at'] ?? ''), $requestNow);

        $lines = [
            '以下是本会话较早内容的历史摘要，仅用于保持上下文连续，不代表用户当前仍处于其中的临时状态。',
        ];
        if ($rangeStart !== '' && $rangeEnd !== '') {
            $lines[] = '覆盖时间：' . $rangeStart . ' 至 ' . $rangeEnd;
        } elseif ($rangeEnd !== '') {
            $lines[] = '覆盖至：' . $rangeEnd;
        }
        if ($generatedAt !== '') {
            $lines[] = '摘要生成时间：' . $generatedAt;
        }
        $lines[] = '判断规则：涉及“正在、刚才、今天、马上、在某地/在做某事、心情、临时计划”等时间敏感内容时，请按上述时间判断是否可能已经过期，不要默认仍然成立。';
        $lines[] = '';
        $lines[] = trim($summary);
        return implode("\n", $lines);
    }

    public static function summaryChunksContext(array $chunks, string $requestNow = ''): string {
        $blocks = [];
        foreach ($chunks as $chunk) {
            $summary = trim((string)($chunk['summary'] ?? ''));
            if ($summary === '') {
                continue;
            }
            $start = ChatContextTime::formatTimestampWithRelative((string)($chunk['covered_start_at'] ?? ''), $requestNow);
            $end = ChatContextTime::formatTimestampWithRelative((string)($chunk['covered_end_at'] ?? ''), $requestNow);
            $range = '';
            if ($start !== '' && $end !== '') {
                $range = '覆盖时间：' . $start . ' 至 ' . $end;
            } elseif ($end !== '') {
                $range = '覆盖至：' . $end;
            }
            $header = '摘要分块 #' . (int)($chunk['id'] ?? 0);
            if ($range !== '') {
                $header .= "\n" . $range;
            }
            $blocks[] = $header . "\n" . $summary;
        }
        if (empty($blocks)) {
            return '';
        }
        return "以下是本会话更早内容的历史摘要分块。它们按时间保存，不代表临时状态仍然成立：\n\n" . implode("\n\n---\n\n", $blocks);
    }

    public static function memoryContext(array $memories, string $requestNow = ''): string {
        return self::layeredMemoryContext($memories, $requestNow);
    }

    public static function memoryV2Context(array $memories, string $requestNow = ''): string {
        $groups = [
            'instruction' => [],
            'preference' => [],
            'fact' => [],
            'project' => [],
            'other' => [],
        ];
        foreach ($memories as $memory) {
            if (!is_array($memory)) {
                continue;
            }
            $content = trim((string)($memory['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $kind = strtolower(trim((string)($memory['kind'] ?? $memory['memory_type'] ?? 'other')));
            if ($kind === 'stable_fact') {
                $kind = 'fact';
            }
            if (!isset($groups[$kind])) {
                $kind = 'other';
            }
            $suffix = [];
            $updatedAt = ChatContextTime::formatTimestampWithRelative((string)($memory['updated_at'] ?? ''), $requestNow);
            if ($updatedAt !== '') {
                $suffix[] = 'updated: ' . $updatedAt;
            }
            if (isset($memory['confidence'])) {
                $suffix[] = 'confidence: ' . number_format((float)$memory['confidence'], 2);
            }
            $prefix = '[memory_id=' . (int)($memory['id'] ?? 0) . ', kind=' . $kind;
            if (isset($memory['confidence'])) {
                $prefix .= ', confidence=' . number_format((float)$memory['confidence'], 2);
            }
            $prefix .= '] ';
            $groups[$kind][] = '- ' . $prefix . $content . (!empty($suffix) ? ' (' . implode(', ', $suffix) . ')' : '');
        }
        $labels = [
            'instruction' => 'Long-term instructions',
            'preference' => 'Stable preferences',
            'fact' => 'Stable facts',
            'project' => 'Projects and long-term context',
            'other' => 'Other long-term memories',
        ];
        $sections = [];
        foreach ($labels as $kind => $label) {
            if (!empty($groups[$kind])) {
                $sections[] = $label . ":\n" . implode("\n", $groups[$kind]);
            }
        }
        if (empty($sections)) {
            return '';
        }
        return "The following are active long-term memories for this user. Treat them as durable context, not as temporary current state. Each item includes memory_id so you can target propose_memory_change when the user corrects or refines an existing memory. If the current user message contradicts a memory, prefer the current message and mention uncertainty when useful.\n\n"
            . implode("\n\n---\n\n", $sections);
    }

    private static function layeredMemoryContext(array $memories, string $requestNow = ''): string {
        $groups = [
            'instruction' => [],
            'preference' => [],
            'stable_fact' => [],
            'project' => [],
            'other' => [],
        ];
        $temporary = [];
        $provisional = [];
        foreach (self::filterRenderableMemories($memories, $requestNow) as $memory) {
            $content = trim((string)($memory['content'] ?? ''));
            $type = self::normalizeMemoryType((string)($memory['memory_type'] ?? ''));
            $subjectKey = trim((string)($memory['subject_key'] ?? ''));
            $governanceStatus = self::normalizeGovernanceStatus((string)($memory['governance_status'] ?? 'classified'));
            $observedAt = ChatContextTime::formatTimestampWithRelative((string)($memory['observed_at'] ?? ''), $requestNow);
            $savedAt = ChatContextTime::formatTimestampWithRelative((string)($memory['updated_at'] ?? $memory['created_at'] ?? ''), $requestNow);
            $expiresAt = ChatContextTime::formatTimestampWithRelative((string)($memory['expires_at'] ?? ''), $requestNow);

            $suffixParts = [];
            if ($subjectKey !== '') {
                $suffixParts[] = '主题键：' . $subjectKey;
            }
            if ($governanceStatus === 'provisional') {
                if ($observedAt !== '') {
                    $suffixParts[] = '观察时间：' . $observedAt;
                }
                if ($savedAt !== '') {
                    $suffixParts[] = '保存/更新时间：' . $savedAt;
                }
                if ($expiresAt !== '') {
                    $suffixParts[] = '模型建议过期时间：' . $expiresAt;
                }
                if (isset($memory['confidence'])) {
                    $suffixParts[] = '置信度：' . number_format((float)$memory['confidence'], 2);
                }
                $provisional[] = '- ' . $content . self::formatMemorySuffix($suffixParts);
                continue;
            }
            if ($type === 'temporary_state') {
                if ($observedAt !== '') {
                    $suffixParts[] = '观察时间：' . $observedAt;
                }
                if ($expiresAt !== '') {
                    $suffixParts[] = '过期时间：' . $expiresAt;
                }
                if (isset($memory['confidence'])) {
                    $suffixParts[] = '置信度：' . number_format((float)$memory['confidence'], 2);
                }
                $temporary[] = '- ' . $content . self::formatMemorySuffix($suffixParts);
                continue;
            }

            if ($savedAt !== '') {
                $suffixParts[] = '保存/更新时间：' . $savedAt;
            }
            if (isset($memory['confidence'])) {
                $suffixParts[] = '置信度：' . number_format((float)$memory['confidence'], 2);
            }
            if ($expiresAt !== '') {
                $suffixParts[] = '过期时间：' . $expiresAt;
            }
            $groups[$type][] = '- ' . $content . self::formatMemorySuffix($suffixParts);
        }

        $labels = [
            'instruction' => '长期指令',
            'preference' => '稳定偏好',
            'stable_fact' => '稳定事实',
            'project' => '项目/长期目标',
            'other' => '其他稳定记忆',
        ];
        $stableSections = [];
        foreach ($labels as $type => $label) {
            if (!empty($groups[$type])) {
                $stableSections[] = $label . "：\n" . implode("\n", $groups[$type]);
            }
        }
        $sections = [];
        if (!empty($provisional)) {
            $sections[] = "新近未治理记忆（provisional memory）：\n"
                . "以下内容已写入长期记忆但尚未完成正式分类、拆分、过期和冲突治理；可优先用于改善连续体验。若其中包含“正在、当前、刚才、今天”等临时措辞，必须结合当前请求时间和当前用户消息谨慎判断，不能无条件当作当前事实。\n"
                . implode("\n", $provisional);
        }
        if (!empty($stableSections)) {
            $sections[] = "稳定记忆（stable memory）：\n" . implode("\n\n", $stableSections);
        }
        if (!empty($temporary)) {
            $sections[] = "近期临时状态（time-sensitive temporary state）：\n"
                . "以下状态只代表观察时间附近可能成立；回答时必须结合当前请求时间、观察时间和过期时间判断，不能默认当作当前事实。\n"
                . implode("\n", $temporary);
        }
        if (empty($sections)) {
            return '';
        }
        return "以下是用户明确保存或系统提炼的长期记忆，已按稳定信息和临时状态分层。低置信、已过期、已被新同主题记忆覆盖的条目已在注入前过滤；临时状态如果与当前用户消息或当前时间冲突，以当前消息和当前时间为准。\n\n"
            . implode("\n\n---\n\n", $sections);
    }

    public static function filterRenderableMemories(array $memories, string $requestNow = ''): array {
        $out = [];
        foreach ($memories as $memory) {
            if (!is_array($memory)) {
                continue;
            }
            $content = trim((string)($memory['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            if (trim($requestNow) !== '' && !ChatMemoryGovernance::shouldInject($memory, $requestNow)) {
                continue;
            }
            $governanceStatus = self::normalizeGovernanceStatus((string)($memory['governance_status'] ?? 'classified'));
            if ($governanceStatus === 'provisional') {
                if (trim($requestNow) !== '' && ChatMemoryGovernance::isExpiredProvisionalTemporary($memory, $requestNow)) {
                    continue;
                }
                $out[] = $memory;
                continue;
            }
            $type = self::normalizeMemoryType((string)($memory['memory_type'] ?? ''));
            if ($type === 'temporary_state') {
                if (!self::hasUsableTimestamp((string)($memory['observed_at'] ?? ''))
                    && !self::hasUsableTimestamp((string)($memory['expires_at'] ?? ''))) {
                    continue;
                }
            }
            $out[] = $memory;
        }
        return $out;
    }

    private static function formatMemorySuffix(array $parts): string {
        return !empty($parts) ? '（' . implode('；', $parts) . '）' : '';
    }

    private static function hasUsableTimestamp(string $timestamp): bool {
        $timestamp = trim($timestamp);
        if ($timestamp === '') {
            return false;
        }
        try {
            new DateTimeImmutable($timestamp, new DateTimeZone(ChatContextTime::TIMEZONE));
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function normalizeMemoryType(string $type): string {
        $type = strtolower(trim($type));
        return in_array($type, ['stable_fact', 'preference', 'project', 'temporary_state', 'instruction', 'other'], true)
            ? $type
            : 'other';
    }

    public static function normalizeGovernanceStatus(string $status): string {
        $status = strtolower(trim($status));
        return in_array($status, ['provisional', 'classified'], true) ? $status : 'classified';
    }

    public static function inferMemoryType(string $content, string $category = ''): string {
        $text = strtolower(trim($category . ' ' . $content));
        if ($text === '') {
            return 'other';
        }
        if (preg_match('/(指令|要求|永远|总是|不要|必须|偏好.*回复|instruction|always|never)/iu', $text)) {
            return 'instruction';
        }
        if (preg_match('/(偏好|喜欢|习惯|希望|更愿意|风格|preference|prefer)/iu', $text)) {
            return 'preference';
        }
        if (preg_match('/(项目|工程|代码库|系统|应用|正在做|长期目标|project|repo|app)/iu', $text)) {
            return 'project';
        }
        if (preg_match('/(今天|刚才|现在|正在|马上|今晚|明天|昨天|心情|状态|上课|开会|睡觉|生病|累|temporary|临时)/iu', $text)) {
            return 'temporary_state';
        }
        if (preg_match('/(事实|使用|位于|身份|职业|设备|系统|stable|fact)/iu', $text)) {
            return 'stable_fact';
        }
        return 'other';
    }

    public static function defaultExpiresAtForType(string $type): ?string {
        return self::normalizeMemoryType($type) === 'temporary_state'
            ? date('Y-m-d H:i:s', time() + 86400)
            : null;
    }
}
