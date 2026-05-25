<?php

class ChatMemoryGovernance {
    public const MIN_CONTEXT_CONFIDENCE = 0.55;

    private const SUBJECT_KEYS = [
        'current_activity',
        'mood',
        'location',
        'availability',
        'schedule',
        'preference.answer_style',
    ];

    private const STALE_POLICIES = [
        'stable',
        'manual',
        'explicit',
        'ttl_4h',
        'ttl_6h',
        'ttl_24h',
        'end_of_day',
        'end_of_tomorrow',
        'schedule_window',
    ];

    public static function validSubjectKeys(): array {
        return self::SUBJECT_KEYS;
    }

    public static function normalizeSubjectKey(string $key): string {
        $key = strtolower(trim($key));
        $aliases = [
            'activity' => 'current_activity',
            'current_state' => 'current_activity',
            'class_status' => 'current_activity',
            'emotion' => 'mood',
            'feeling' => 'mood',
            'place' => 'location',
            'whereabouts' => 'location',
            'busy_status' => 'availability',
            'answer_style' => 'preference.answer_style',
            'response_style' => 'preference.answer_style',
        ];
        if (isset($aliases[$key])) {
            $key = $aliases[$key];
        }
        return in_array($key, self::SUBJECT_KEYS, true) ? $key : '';
    }

    public static function normalizeStalePolicy(string $policy): string {
        $policy = strtolower(trim($policy));
        return in_array($policy, self::STALE_POLICIES, true) ? $policy : '';
    }

    public static function inferSubjectKey(string $content, string $category = '', string $memoryType = ''): string {
        $type = strtolower(trim($memoryType));
        $text = trim($category . ' ' . $content);
        if ($text === '') {
            return '';
        }

        if ($type === 'preference' && preg_match('/(回答|回复|简洁|详细|中文|英文|语气|风格|称呼|answer|reply|style|concise|detail)/iu', $text)) {
            return 'preference.answer_style';
        }
        if (in_array($type, ['stable_fact', 'preference', 'project', 'instruction'], true)
            && !self::hasStrongCurrentMarker($text)) {
            return '';
        }
        if (preg_match('/(心情|情绪|难过|开心|焦虑|紧张|生气|崩溃|烦|累|疲惫|mood|feeling|emotion)/iu', $text)) {
            return 'mood';
        }
        if (preg_match('/(在家|到家|回家|在学校|到学校|回学校|返校|在公司|到公司|回公司|在办公室|回办公室|在宿舍|回宿舍|在路上|地铁|公交|机场|车站|位置|地点|location|where)/iu', $text)) {
            return 'location';
        }
        if (preg_match('/(有空|没空|忙|很忙|不方便|方便|在线|离开|availability|available|busy)/iu', $text)) {
            return 'availability';
        }
        if (preg_match('/(上课|下课|开会|会议|考试|面试|预约|截止|ddl|日程|安排|计划|schedule|meeting|exam|interview)/iu', $text)) {
            return preg_match('/(正在|现在|刚才|马上|上课|下课|开会|忙)/iu', $text) ? 'current_activity' : 'schedule';
        }
        if (preg_match('/(正在|现在|刚才|马上|在做|写代码|学习|睡觉|吃饭|工作|上班|current|activity)/iu', $text)) {
            return 'current_activity';
        }

        return '';
    }

    public static function isTimeSensitiveText(string $text): bool {
        $text = trim($text);
        if ($text === '') {
            return false;
        }
        return (bool)preg_match('/(正在|现在|刚才|今天|今晚|明天|马上|待会|一会儿|这会儿|目前|刚刚|心情|情绪|在路上|在家|到家|回家|在学校|到学校|回学校|返校|在公司|到公司|回公司|在办公室|回办公室|在宿舍|回宿舍|上课|下课|开会|有空|没空|忙|临时|temporary|right now|today|tonight|tomorrow)/iu', $text);
    }

    public static function shouldSupersedeSubject(string $subjectKey): bool {
        return in_array(self::normalizeSubjectKey($subjectKey), [
            'current_activity',
            'mood',
            'location',
            'availability',
            'preference.answer_style',
        ], true);
    }

    public static function shouldTreatAsTemporary(string $content, string $category, string $memoryType, string $subjectKey): bool {
        $type = strtolower(trim($memoryType));
        $text = trim($category . ' ' . $content);
        if ($type === 'temporary_state') {
            return true;
        }
        if (self::looksLikeDurableText($text) && !self::hasStrongCurrentMarker($text)) {
            return false;
        }
        if (in_array($type, ['stable_fact', 'preference', 'project', 'instruction'], true) && !self::hasStrongCurrentMarker($text)) {
            return false;
        }
        if (in_array($subjectKey, ['current_activity', 'mood', 'location', 'availability', 'schedule'], true)) {
            return true;
        }
        return $type === 'other' && self::isTimeSensitiveText($text);
    }

    public static function isExpired(array $memory, string $baseTime = ''): bool {
        $expiresAt = trim((string)($memory['expires_at'] ?? ''));
        if ($expiresAt === '') {
            return false;
        }
        try {
            $tz = new DateTimeZone(ChatContextTime::TIMEZONE);
            $expiry = new DateTimeImmutable($expiresAt, $tz);
            return $expiry <= self::baseTime($baseTime);
        } catch (Throwable $e) {
            return true;
        }
    }

    public static function isExpiredProvisionalTemporary(array $memory, string $baseTime = ''): bool {
        if (self::normalizeGovernanceStatus((string)($memory['governance_status'] ?? 'classified')) !== 'provisional') {
            return false;
        }
        if (strtolower(trim((string)($memory['memory_type'] ?? ''))) !== 'temporary_state') {
            return false;
        }
        return self::isExpired($memory, $baseTime);
    }

    public static function contextEligibilitySql(string $nowParam = ':now', string $minConfidenceParam = ':min_confidence'): string {
        return "enabled = 1
            AND confidence >= {$minConfidenceParam}
            AND (
                (
                    governance_status = 'provisional'
                    AND superseded_by_id = 0
                    AND NOT (
                        memory_type = 'temporary_state'
                        AND expires_at IS NOT NULL
                        AND expires_at <> ''
                        AND expires_at <= {$nowParam}
                    )
                )
                OR (
                    governance_status <> 'provisional'
                    AND superseded_by_id = 0
                    AND (expires_at IS NULL OR expires_at = '' OR expires_at > {$nowParam})
                )
            )";
    }

    public static function resolveExpiry(string $memoryType, string $subjectKey, string $content, string $category = '', $explicitExpiresAt = null, string $baseTime = ''): array {
        $explicit = trim((string)$explicitExpiresAt);
        if ($explicit !== '') {
            return [
                'expires_at' => ChatContextTime::normalizeTimestamp($explicit),
                'stale_policy' => 'explicit',
            ];
        }

        $subjectKey = self::normalizeSubjectKey($subjectKey);
        $temporary = self::shouldTreatAsTemporary($content, $category, $memoryType, $subjectKey);
        if (!$temporary) {
            return ['expires_at' => null, 'stale_policy' => 'stable'];
        }

        $base = self::baseTime($baseTime);
        $text = trim($category . ' ' . $content);
        if ($subjectKey === 'mood') {
            return ['expires_at' => $base->setTime(23, 59, 59)->format('Y-m-d H:i:s'), 'stale_policy' => 'end_of_day'];
        }
        if ($subjectKey === 'current_activity' || $subjectKey === 'availability') {
            return ['expires_at' => $base->modify('+4 hours')->format('Y-m-d H:i:s'), 'stale_policy' => 'ttl_4h'];
        }
        if ($subjectKey === 'location') {
            return ['expires_at' => $base->modify('+6 hours')->format('Y-m-d H:i:s'), 'stale_policy' => 'ttl_6h'];
        }
        if ($subjectKey === 'schedule') {
            if (preg_match('/(今天|今晚|today|tonight)/iu', $text)) {
                return ['expires_at' => $base->setTime(23, 59, 59)->format('Y-m-d H:i:s'), 'stale_policy' => 'end_of_day'];
            }
            if (preg_match('/(明天|tomorrow)/iu', $text)) {
                return ['expires_at' => $base->modify('+1 day')->setTime(23, 59, 59)->format('Y-m-d H:i:s'), 'stale_policy' => 'end_of_tomorrow'];
            }
            return ['expires_at' => $base->modify('+48 hours')->format('Y-m-d H:i:s'), 'stale_policy' => 'schedule_window'];
        }

        return ['expires_at' => $base->modify('+24 hours')->format('Y-m-d H:i:s'), 'stale_policy' => 'ttl_24h'];
    }

    public static function shouldInject(array $memory, string $baseTime = ''): bool {
        $governanceStatus = self::normalizeGovernanceStatus((string)($memory['governance_status'] ?? 'classified'));
        $isProvisional = $governanceStatus === 'provisional';
        if (array_key_exists('enabled', $memory) && empty($memory['enabled'])) {
            return false;
        }
        if (self::isExpiredProvisionalTemporary($memory, $baseTime)) {
            return false;
        }
        if (isset($memory['confidence']) && (float)$memory['confidence'] < self::MIN_CONTEXT_CONFIDENCE) {
            return false;
        }
        if (!empty($memory['superseded_by_id'])) {
            return false;
        }
        if (!$isProvisional && self::isExpired($memory, $baseTime)) {
            return false;
        }
        return true;
    }

    public static function inferCurrentStateUpdateSubject(string $text): string {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (self::looksLikeStateQuestion($text)) {
            return '';
        }
        if (preg_match('/(我|俺|本人|这边|用户|user)/iu', $text) !== 1) {
            return '';
        }
        if (preg_match('/(有空|没空|不方便|方便|有时间|没时间|忙|很忙|available|busy)/iu', $text)) {
            return 'availability';
        }
        if (preg_match('/(心情|情绪|难过|开心|好多了|不好|焦虑|紧张|生气|崩溃|烦|累|疲惫|mood|feeling|emotion)/iu', $text)) {
            return 'mood';
        }
        if (preg_match('/(在家|到家|回家|在学校|到学校|回学校|返校|在公司|到公司|回公司|在办公室|回办公室|在宿舍|回宿舍|在路上|地铁|公交|机场|车站|location|where)/iu', $text)) {
            return 'location';
        }
        if (preg_match('/(正在|现在|目前|这会儿|刚刚|刚才|已经|上课|下课|开会|散会|工作|上班|下班|睡觉|醒了|吃饭|学习|写代码|current|activity)/iu', $text)) {
            return 'current_activity';
        }
        return '';
    }

    public static function filterMemoriesAgainstCurrentMessage(array $memories, string $currentMessage, string $requestNow = ''): array {
        $currentSubject = self::inferCurrentStateUpdateSubject($currentMessage);
        if ($currentSubject === '') {
            return $memories;
        }
        $out = [];
        foreach ($memories as $memory) {
            if (!is_array($memory) || !self::shouldSuppressForCurrentSubject($memory, $currentSubject, $requestNow)) {
                $out[] = $memory;
            }
        }
        return $out;
    }

    public static function shouldSuppressForCurrentMessage(array $memory, string $currentMessage, string $requestNow = ''): bool {
        $currentSubject = self::inferCurrentStateUpdateSubject($currentMessage);
        return $currentSubject !== '' && self::shouldSuppressForCurrentSubject($memory, $currentSubject, $requestNow);
    }

    private static function shouldSuppressForCurrentSubject(array $memory, string $currentSubject, string $requestNow = ''): bool {
        if (self::normalizeGovernanceStatus((string)($memory['governance_status'] ?? 'classified')) === 'provisional') {
            return false;
        }
        $subjectKey = self::normalizeSubjectKey((string)($memory['subject_key'] ?? ''));
        if ($subjectKey === '' || $subjectKey !== $currentSubject) {
            return false;
        }
        if (!in_array($subjectKey, ['current_activity', 'mood', 'location', 'availability'], true)) {
            return false;
        }
        $type = strtolower(trim((string)($memory['memory_type'] ?? '')));
        if ($type !== 'temporary_state') {
            return false;
        }
        $observedAt = ChatContextTime::normalizeTimestamp((string)($memory['observed_at'] ?? ''));
        $base = ChatContextTime::normalizeTimestamp($requestNow);
        if ($observedAt !== '' && $base !== '') {
            try {
                $tz = new DateTimeZone(ChatContextTime::TIMEZONE);
                return new DateTimeImmutable($observedAt, $tz) <= new DateTimeImmutable($base, $tz);
            } catch (Throwable $e) {
                return true;
            }
        }
        return true;
    }

    private static function looksLikeStateQuestion(string $text): bool {
        if (preg_match('/[?？]/u', $text)) {
            return true;
        }
        if (preg_match('/(什么|怎么|为何|为什么|哪|哪里|哪儿|谁|几|多少|吗|么|是不是|是否|能不能|可以吗|记得|还记得|我说|我提到|我刚才说|之前说|刚才说|刚刚说)/u', $text)) {
            return true;
        }
        return false;
    }

    private static function hasStrongCurrentMarker(string $text): bool {
        return (bool)preg_match('/(正在|现在|当前|目前|刚才|刚刚|今天|今晚|明天|马上|待会|一会儿|这会儿|此刻|临时|current|currently|right now|today|tonight|tomorrow)/iu', $text);
    }

    private static function looksLikeDurableText(string $text): bool {
        if (trim($text) === '') {
            return false;
        }
        return (bool)preg_match('/(长期|稳定|一直|经常|通常|习惯|偏好|喜欢|希望|倾向|态度|认为|相信|重视|在意|害怕|担心|不安全感|能力|具备|能够|擅长|容易|身份|学生|职业|住在|居住|宿舍|项目|代码库|技术栈|框架|使用.*(?:PHP|Go|Docker|MySQL|SQLite|Vue|React)|long[- ]?term|stable|preference|project|repo|tech stack|ability)/iu', $text);
    }

    private static function normalizeGovernanceStatus(string $status): string {
        $status = strtolower(trim($status));
        return in_array($status, ['provisional', 'classified'], true) ? $status : 'classified';
    }

    private static function baseTime(string $baseTime = ''): DateTimeImmutable {
        $tz = new DateTimeZone(ChatContextTime::TIMEZONE);
        $value = trim($baseTime) !== '' ? $baseTime : app_now();
        try {
            return new DateTimeImmutable($value, $tz);
        } catch (Throwable $e) {
            return new DateTimeImmutable('now', $tz);
        }
    }
}
