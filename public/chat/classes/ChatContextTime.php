<?php

class ChatContextTime {
    public const TIMEZONE = 'Asia/Shanghai';

    public static function formatTimestampWithRelative(string $timestamp, string $baseTime = ''): string {
        $absolute = self::normalizeTimestamp($timestamp);
        if ($absolute === '') {
            return '';
        }
        $relative = self::relativeTimeLabel($absolute, $baseTime);
        return $relative !== '' ? $absolute . '（' . $relative . '）' : $absolute;
    }

    public static function prefixMessageTime(string $content, string $messageTime, string $label = '消息时间'): string {
        $content = trim($content);
        if ($messageTime === '') {
            return $content;
        }
        return $label . '：' . $messageTime . "\n" . $content;
    }

    public static function normalizeTimestamp(string $timestamp): string {
        $timestamp = trim($timestamp);
        if ($timestamp === '') {
            return '';
        }
        try {
            $dt = new DateTimeImmutable($timestamp, new DateTimeZone(self::TIMEZONE));
            return $dt->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return $timestamp;
        }
    }

    public static function relativeTimeLabel(string $timestamp, string $baseTime = ''): string {
        try {
            $tz = new DateTimeZone(self::TIMEZONE);
            $target = new DateTimeImmutable($timestamp, $tz);
            $base = trim($baseTime) !== '' ? new DateTimeImmutable($baseTime, $tz) : new DateTimeImmutable('now', $tz);
        } catch (Throwable $e) {
            return '';
        }

        $diff = $base->getTimestamp() - $target->getTimestamp();
        $future = $diff < 0;
        $seconds = abs($diff);

        if ($seconds < 60) {
            $value = max(1, $seconds);
            $unit = '秒';
        } elseif ($seconds < 3600) {
            $value = (int)floor($seconds / 60);
            $unit = '分钟';
        } elseif ($seconds < 86400) {
            $value = (int)floor($seconds / 3600);
            $unit = '小时';
        } elseif ($seconds < 2592000) {
            $value = (int)floor($seconds / 86400);
            $unit = '天';
        } elseif ($seconds < 31536000) {
            $value = (int)floor($seconds / 2592000);
            $unit = '个月';
        } else {
            $value = (int)floor($seconds / 31536000);
            $unit = '年';
        }

        $value = max(1, $value);
        return $future ? $value . $unit . '后' : $value . $unit . '前';
    }
}
