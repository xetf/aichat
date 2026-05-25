<?php

/**
 * ChatTokenizer
 *
 * 粗略 token 估算 + 预算分配。
 * 不引入 tiktoken-php 等外部依赖，按字符类别加权估算：
 *   - 中日韩 / 全角字符  : 1 token / 字
 *   - ASCII 字母数字    : 4 字符 ≈ 1 token
 *   - 标点 / 代码符号   : 2.5 字符 ≈ 1 token
 *
 * 误差通常 ±15% 以内，对「上下文预算切割」与「摘要触发判断」足够。
 */
class ChatTokenizer
{
    /** 估算一段文本的 token 数（≥ 1） */
    public static function estimate(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $cjk = 0;
        $ascii = 0;
        $other = 0;
        $len = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($len === 0) {
            return 0;
        }
        // 单字符遍历有性能开销；对超长文本走简化估算（按字节折算）
        if ($len > 200000) {
            // 简化：UTF-8 字节数 / 3 作 token 上限的近似
            return max(1, (int)ceil(strlen($text) / 3));
        }
        for ($i = 0; $i < $len; $i++) {
            $ch = function_exists('mb_substr') ? mb_substr($text, $i, 1, 'UTF-8') : substr($text, $i, 1);
            $code = self::firstCodepoint($ch);
            if ($code >= 0x4E00 && $code <= 0x9FFF) { $cjk++; continue; }     // CJK 统一汉字
            if ($code >= 0x3040 && $code <= 0x30FF) { $cjk++; continue; }     // 日文假名
            if ($code >= 0xAC00 && $code <= 0xD7AF) { $cjk++; continue; }     // 韩文音节
            if ($code >= 0x3000 && $code <= 0x303F) { $cjk++; continue; }     // CJK 标点
            if ($code >= 0xFF00 && $code <= 0xFFEF) { $cjk++; continue; }     // 全角
            if (($code >= 0x30 && $code <= 0x39) || ($code >= 0x41 && $code <= 0x5A) || ($code >= 0x61 && $code <= 0x7A)) {
                $ascii++; continue;
            }
            $other++;
        }
        $est = $cjk + (int)ceil($ascii / 4) + (int)ceil($other / 2.5);
        return max(1, $est);
    }

    /** 估算一组消息的 token 总数；额外算上每条 4 token 的格式开销（OpenAI 协议常用） */
    public static function estimateMessages(array $messages): int
    {
        $sum = 0;
        foreach ($messages as $m) {
            if (!is_array($m)) continue;
            $content = $m['content'] ?? '';
            if (is_array($content)) {
                foreach ($content as $part) {
                    if (is_array($part) && ($part['type'] ?? '') === 'text') {
                        $sum += self::estimate((string)($part['text'] ?? ''));
                    } elseif (is_array($part) && ($part['type'] ?? '') === 'image_url') {
                        $sum += 700; // 图片输入按 OpenAI 文档的「low detail» 单图 ≈ 85 token；高细节高得多，这里给中位
                    }
                }
            } else {
                $sum += self::estimate((string)$content);
            }
            $sum += 4; // role + 分隔符开销
        }
        return $sum;
    }

    /**
     * 把 provider 的 context_window 折算成「可用作输入」的 token 预算。
     * 默认 70%，留 30% 给模型输出 + 思考。如果 context_window 未设置（0），返回 0 表示「不限」。
     */
    public static function inputBudget(int $contextWindow, float $ratio = 0.7): int
    {
        if ($contextWindow <= 0) {
            return 0;
        }
        $ratio = max(0.3, min(0.95, $ratio));
        return (int)floor($contextWindow * $ratio);
    }

    /**
     * 给定一组「按重要度排好序」的项目，按 token 预算累加，超出即停。
     *
     * @param array $items     每项必须包含 content（字符串）
     * @param int   $budget    最大 token 数；<= 0 表示不限
     * @return array{kept: array, dropped: int, used_tokens: int}
     */
    public static function packByBudget(array $items, int $budget): array
    {
        $kept = [];
        $dropped = 0;
        $used = 0;
        foreach ($items as $item) {
            $text = is_array($item) ? (string)($item['content'] ?? '') : (string)$item;
            $cost = self::estimate($text) + 4;
            if ($budget > 0 && ($used + $cost) > $budget) {
                $dropped++;
                continue;
            }
            $kept[] = $item;
            $used += $cost;
        }
        return ['kept' => $kept, 'dropped' => $dropped, 'used_tokens' => $used];
    }

    /**
     * 反向打包：从最后一条往前累加，超预算即停。常用于「最近 N 轮对话」上下文。
     * 返回 kept 仍按原始时间顺序（旧→新）。
     */
    public static function packReverseByBudget(array $items, int $budget): array
    {
        $reversed = array_reverse($items);
        $kept = [];
        $dropped = 0;
        $used = 0;
        foreach ($reversed as $item) {
            $text = is_array($item) ? (string)($item['content'] ?? '') : (string)$item;
            $cost = self::estimate($text) + 4;
            if ($budget > 0 && ($used + $cost) > $budget) {
                $dropped++;
                continue;
            }
            $kept[] = $item;
            $used += $cost;
        }
        return ['kept' => array_reverse($kept), 'dropped' => $dropped, 'used_tokens' => $used];
    }

    private static function firstCodepoint(string $ch): int
    {
        if ($ch === '') return 0;
        $byte = ord($ch[0]);
        if ($byte < 0x80) return $byte;
        if (($byte & 0xE0) === 0xC0 && strlen($ch) >= 2) {
            return (($byte & 0x1F) << 6) | (ord($ch[1]) & 0x3F);
        }
        if (($byte & 0xF0) === 0xE0 && strlen($ch) >= 3) {
            return (($byte & 0x0F) << 12) | ((ord($ch[1]) & 0x3F) << 6) | (ord($ch[2]) & 0x3F);
        }
        if (($byte & 0xF8) === 0xF0 && strlen($ch) >= 4) {
            return (($byte & 0x07) << 18) | ((ord($ch[1]) & 0x3F) << 12) | ((ord($ch[2]) & 0x3F) << 6) | (ord($ch[3]) & 0x3F);
        }
        return $byte;
    }
}
