<?php

final class ChatStreamDiagnostics
{
    public static function enabled(array $provider = []): bool
    {
        if (!class_exists('AppConfig') || !AppConfig::bool('CHAT_AI_STREAM_DIAGNOSTICS', false)) {
            return false;
        }

        $filter = trim(AppConfig::get('CHAT_AI_STREAM_DIAGNOSTICS_MODEL', ''));
        if ($filter === '') {
            return true;
        }

        return stripos((string)($provider['model'] ?? ''), $filter) !== false;
    }

    public static function log(string $turnId, string $stage, array $context = []): void
    {
        if (!class_exists('AppConfig')) {
            return;
        }

        $path = self::logPath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $entry = [
            'time' => date('c'),
            'stage' => $stage,
            'turn_id' => $turnId,
            'request_path' => $_SERVER['PHP_SELF'] ?? 'cli',
            'context' => $context,
        ];

        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL;
        @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
    }

    public static function textSummary(string $text, ?int $limit = null): array
    {
        $limit = $limit ?? self::rawLimit();
        $bytes = strlen($text);
        $chars = self::textLength($text);
        $preview = self::clip($text, $limit);

        $summary = [
            'bytes' => $bytes,
            'chars' => $chars,
            'truncated' => strlen($preview) < $bytes,
        ];

        if (self::includeText()) {
            $summary['text'] = $preview;
        }

        return $summary;
    }

    public static function textLength(string $text): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }
        return strlen($text);
    }

    public static function rawLimit(): int
    {
        if (!class_exists('AppConfig')) {
            return 20000;
        }
        return max(1000, min(200000, AppConfig::int('CHAT_AI_STREAM_DIAGNOSTICS_RAW_LIMIT', 20000)));
    }

    private static function includeText(): bool
    {
        if (!class_exists('AppConfig')) {
            return true;
        }
        return AppConfig::bool('CHAT_AI_STREAM_DIAGNOSTICS_INCLUDE_TEXT', true);
    }

    private static function logPath(): string
    {
        $privateRoot = defined('APP_PRIVATE_ROOT') ? APP_PRIVATE_ROOT : dirname(__DIR__, 3) . '/private';
        $default = $privateRoot . '/storage/logs/chat-stream-diagnostics-' . date('Ymd') . '.ndjson';
        return AppConfig::path('CHAT_AI_STREAM_DIAGNOSTICS_PATH', $default);
    }

    private static function clip(string $text, int $limit): string
    {
        if (strlen($text) <= $limit) {
            return $text;
        }

        if (function_exists('mb_strcut')) {
            return mb_strcut($text, 0, $limit, 'UTF-8') . '...[truncated]';
        }

        return substr($text, 0, $limit) . '...[truncated]';
    }
}
