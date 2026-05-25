<?php

class ChatSummaryHistoryGuard {
    public static function guard(string $summary, string $coveredStartAt = '', string $coveredEndAt = ''): string {
        $summary = self::stripWrapper($summary);
        if ($summary === '') {
            return '';
        }
        if (!ChatMemoryGovernance::isTimeSensitiveText($summary)) {
            return $summary;
        }
        $summary = self::annotateUnanchoredTimeSensitiveLines($summary, $coveredStartAt, $coveredEndAt);
        $range = '';
        $start = ChatContextTime::normalizeTimestamp($coveredStartAt);
        $end = ChatContextTime::normalizeTimestamp($coveredEndAt);
        if ($start !== '' && $end !== '') {
            $range = '覆盖时间：' . $start . ' 至 ' . $end . '。';
        } elseif ($end !== '') {
            $range = '覆盖至：' . $end . '。';
        }
        return "[时间敏感历史摘要]\n"
            . $range
            . "以下内容来自历史对话，其中“正在、现在、今天、刚才、马上、在某地/在做某事、心情、临时计划”等状态不得直接视为当前事实，必须结合当前请求时间重新判断。\n\n"
            . $summary;
    }

    public static function stripWrapper(string $summary): string {
        $summary = trim($summary);
        if ($summary === '' || strpos($summary, '[时间敏感历史摘要]') !== 0) {
            return $summary;
        }
        $parts = preg_split('/\R\R/u', $summary, 2);
        if (is_array($parts) && count($parts) === 2) {
            return trim((string)$parts[1]);
        }
        return trim((string)preg_replace('/^\[时间敏感历史摘要\]\R?.*$/us', '', $summary));
    }

    public static function hasWrapper(string $summary): bool {
        return strpos(trim($summary), '[时间敏感历史摘要]') === 0;
    }

    private static function annotateUnanchoredTimeSensitiveLines(string $summary, string $coveredStartAt = '', string $coveredEndAt = ''): string {
        $lines = preg_split('/\R/u', $summary);
        if (!is_array($lines)) {
            return $summary;
        }
        $label = self::historicalStateLabel($coveredStartAt, $coveredEndAt);
        foreach ($lines as &$line) {
            $trimmed = trim((string)$line);
            if ($trimmed === ''
                || preg_match('/^\[[^\]]+\]$/u', $trimmed)
                || preg_match('/^(覆盖时间|覆盖至|摘要生成时间|判断规则|以下内容)/u', $trimmed)) {
                continue;
            }
            if (!ChatMemoryGovernance::isTimeSensitiveText($trimmed) || self::hasHistoricalAnchor($trimmed)) {
                continue;
            }
            if (preg_match('/^(\s*(?:[-*]\s*|\d+[\.)]\s*)?)(.+)$/u', (string)$line, $m)) {
                $line = $m[1] . $label . '：' . trim((string)$m[2]);
            } else {
                $line = $label . '：' . $trimmed;
            }
        }
        unset($line);
        return trim(implode("\n", $lines));
    }

    private static function hasHistoricalAnchor(string $line): bool {
        return (bool)preg_match('/(20\d{2}[-\/年]\d{1,2}[-\/月]\d{1,2}|20\d{2}[-\/年]\d{1,2}|曾|当时|此前|之前|历史|提到|表示|说过|记录|发生于|观察时间|消息时间|覆盖时间|\d+\s*(秒|分钟|小时|天|个月|年)(前|后))/u', $line);
    }

    private static function historicalStateLabel(string $coveredStartAt = '', string $coveredEndAt = ''): string {
        $start = ChatContextTime::normalizeTimestamp($coveredStartAt);
        $end = ChatContextTime::normalizeTimestamp($coveredEndAt);
        if ($start !== '' && $end !== '') {
            return '历史状态（' . $start . ' 至 ' . $end . '）';
        }
        if ($end !== '') {
            return '历史状态（截至 ' . $end . '）';
        }
        return '历史状态（发生于摘要覆盖时间内）';
    }
}
