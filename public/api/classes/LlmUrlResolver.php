<?php
/**
 * @file LlmUrlResolver.php
 * @brief 大模型 base_url 智能规范化 + 候选生成
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 设计要点：
 * - 不同提供商的端点路径不同（OpenAI/中转站走 /v1/chat/completions，DeepSeek 官方走 /chat/completions）
 * - 用户经常只填 host 或 host+/v1，系统应当尽量"猜对"，但不能误伤已经填对的情况
 * - 因此分两层：
 *     normalize(url)  → 保存时调用，仅对**明确缺末端**的情况补全；其他保留原值
 *     candidates(url) → 测试连通性时调用，列出所有合理候选按优先级排队探测
 */

class LlmUrlResolver
{
    /**
     * 已知的 chat completions 端点后缀（用于判断"已经是完整端点"）。
     * 注意 /completions 单独写在前会误匹配 /chat/completions 的子串，所以用边界匹配。
     */
    private const KNOWN_ENDPOINT_SUFFIXES = [
        '/chat/completions',
        '/messages',           // Anthropic 风格
        '/v1/responses',       // OpenAI 新 Responses API
        '/completions',        // 旧版 completions（兜底）
    ];

    /**
     * 保守规范化：只在"几乎肯定该补"的场景下追加 /chat/completions。
     *
     * 规则：
     *   1. 已是完整端点（以 KNOWN_ENDPOINT_SUFFIXES 之一结尾）→ 不变
     *   2. path 形如 /v1、/v2 等版本号目录 → 追加 /chat/completions
     *   3. 其他情况（host-only、自定义路径）→ 保留原值，让"测试连通性"去探测
     *
     * @param string $url 用户输入的 base URL
     * @return string 规范化后的 URL（已 trim、已去末尾斜杠）
     */
    public static function normalize(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        // 移除末尾斜杠（保留协议中的 //）
        $url = self::stripTrailingSlash($url);

        if (self::isOpenRouterBase($url)) {
            return self::openRouterChatEndpoint();
        }

        if (self::isKnownEndpoint($url)) {
            return $url;
        }

        if (self::endsWithVersionSegment($url)) {
            return $url . '/chat/completions';
        }

        // 其他情况一律保持原样
        return $url;
    }

    /**
     * 生成测试连通性时按优先级排序的候选 URL 列表。
     *
     * 例：
     *   https://x.com           → [原始, 原始/v1/chat/completions, 原始/chat/completions]
     *   https://x.com/v1        → [原始/chat/completions, 原始]
     *   https://x.com/chat/completions → [原始]
     *   https://x.com/api       → [原始, 原始/v1/chat/completions, 原始/chat/completions]
     *
     * @param string $url 用户输入的 base URL
     * @return string[] 去重后的候选数组（顺序即优先级）
     */
    public static function candidates(string $url): array
    {
        $url = self::stripTrailingSlash(trim($url));
        if ($url === '') {
            return [];
        }

        $list = [];

        if (self::isOpenRouterBase($url)) {
            return [self::openRouterChatEndpoint()];
        }

        // 1. 已是完整端点：只试它本身
        if (self::isKnownEndpoint($url)) {
            $list[] = $url;
            return $list;
        }

        // 2. 已带版本号目录（/v1）：优先试 url/chat/completions，再试 url 原值
        if (self::endsWithVersionSegment($url)) {
            $list[] = $url . '/chat/completions';
            $list[] = $url; // 兜底：极少数中转站把 /v1 本身就当端点
            return self::dedupe($list);
        }

        // 3. host-only 或自定义路径：依次试
        //    a) 原值（用户可能已经把端点写对了，只是没用 /v1 前缀，例如 deepseek 风格）
        //    b) 原值 + /v1/chat/completions（OpenAI 兼容主流）
        //    c) 原值 + /chat/completions（DeepSeek 风格 / 部分网关）
        $list[] = $url;
        $list[] = $url . '/v1/chat/completions';
        $list[] = $url . '/chat/completions';
        return self::dedupe($list);
    }

    /** 判断 URL 是否以已知 chat completions 端点后缀结尾。 */
    public static function isKnownEndpoint(string $url): bool
    {
        $lower = strtolower($url);
        foreach (self::KNOWN_ENDPOINT_SUFFIXES as $suffix) {
            if (self::endsWith($lower, $suffix)) {
                return true;
            }
        }
        return false;
    }

    /** 判断 URL 是否以 /v\d+ 版本号目录结尾（不含端点）。 */
    public static function endsWithVersionSegment(string $url): bool
    {
        return (bool) preg_match('#/v\d+$#i', $url);
    }

    /** 去除末尾斜杠，但保留协议中的 //（如 https://）。 */
    private static function stripTrailingSlash(string $url): string
    {
        // 至少保留 scheme://host 这部分
        return preg_replace('#(?<!:)/+$#', '', $url) ?? $url;
    }

    private static function endsWith(string $haystack, string $needle): bool
    {
        $len = strlen($needle);
        if ($len === 0) return true;
        return substr($haystack, -$len) === $needle;
    }

    private static function isOpenRouterBase(string $url): bool
    {
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host !== 'openrouter.ai' && $host !== 'api.openrouter.ai') {
            return false;
        }

        $path = self::stripTrailingSlash((string)(parse_url($url, PHP_URL_PATH) ?: ''));
        return in_array($path, ['', '/', '/api', '/api/v1', '/v1'], true);
    }

    private static function openRouterChatEndpoint(): string
    {
        return 'https://openrouter.ai/api/v1/chat/completions';
    }

    /** 保序去重 */
    private static function dedupe(array $list): array
    {
        $seen = [];
        $out = [];
        foreach ($list as $u) {
            if (!isset($seen[$u])) {
                $seen[$u] = true;
                $out[] = $u;
            }
        }
        return $out;
    }
}
