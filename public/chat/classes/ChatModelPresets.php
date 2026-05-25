<?php

require_once __DIR__ . '/ChatProviderEndpointResolver.php';

/**
 * 聊天模型预设库 + 按模型 ID 自动推断能力。
 *
 * 设计目标：
 *  - 用户在后台只需要填 base_url + api_key + model 名；其它字段（能力、上下文、推理、最大输出）
 *    由 detect() 通过模型名匹配规则给出建议默认值，省去手填 JSON 的负担。
 *  - 中转站（NewAPI / OpenRouter / 各类代理）大部分模型 ID 都遵循「厂商/家族/版本」命名约定，
 *    所以基于 ID 的正则匹配命中率很高。
 *  - 用户保留覆盖权：UI 上每项能力都是复选框 / 输入框，预设只是提示。
 *
 * 能力描述符 (capabilities) 标准结构：
 * {
 *   "input":   { "text": bool, "image": bool, "file_text": bool, "audio": bool },
 *   "output":  { "text": bool, "image": bool, "audio": bool },
 *   "features":{ "streaming": bool, "function_calling": bool, "json_mode": bool,
 *                "reasoning": bool, "web_search": bool, "prompt_caching": bool },
 *   "limits":  { "context_window": int, "max_output_tokens": int,
 *                "max_image_input": int, "max_image_size_mb": int }
 * }
 */
class ChatModelPresets
{
    /**
     * 全部能力字段在不被识别时的「保守默认值」：能用最小子集。
     * 任何 normalize() 调用都会以此为基底向上合并。
     */
    public static function baseDefaults(): array
    {
        return [
            'input' => [
                'text' => true,
                'image' => false,
                'image_tool' => false,
                'file_text' => false,
                'audio' => false,
            ],
            'output' => [
                'text' => true,
                'image' => false,
                'audio' => false,
            ],
            'features' => [
                'streaming' => true,
                'function_calling' => false,
                'json_mode' => false,
                'reasoning' => false,
                'reasoning_status_only' => false,
                'web_search' => false,
                'prompt_caching' => false,
                'embedding' => false,
            ],
            'limits' => [
                'context_window' => 0,
                'max_output_tokens' => 0,
                'max_image_input' => 0,
                'max_image_size_mb' => 0,
            ],
        ];
    }

    /**
     * 把任意嵌套数组 / 缺失字段补齐为完整的能力描述符。
     * 同时保留未知扩展字段（向前兼容）。
     */
    public static function normalize($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            $value = [];
        }
        return self::deepMerge(self::baseDefaults(), $value);
    }

    private static function deepMerge(array $base, array $override): array
    {
        foreach ($override as $key => $val) {
            if (is_array($val) && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = self::deepMerge($base[$key], $val);
            } else {
                $base[$key] = $val;
            }
        }
        return $base;
    }

    /**
     * 后台「一键预设」按钮要展示的清单。
     * 每项含 key / label / model / 推荐 base_url（中转站可改）/ provider_type / 完整能力包。
     */
    public static function presets(): array
    {
        $list = [
            'gpt-4o' => [
                'label' => 'GPT-4o',
                'icon' => '🟢',
                'description' => 'OpenAI 旗舰多模态，128K 上下文，支持视觉、函数调用、JSON 模式。',
                'provider_type' => 'openai_compatible',
                'base_url' => 'https://api.openai.com/v1/chat/completions',
                'model' => 'gpt-4o',
                'reasoning_effort' => '',
                'capabilities' => self::buildCaps([
                    'input' => ['image' => true, 'file_text' => true],
                    'features' => ['function_calling' => true, 'json_mode' => true, 'streaming' => true],
                    'limits' => ['context_window' => 128000, 'max_output_tokens' => 16384, 'max_image_input' => 10, 'max_image_size_mb' => 20],
                ]),
            ],
            'gpt-4o-mini' => [
                'label' => 'GPT-4o mini',
                'icon' => '🟢',
                'description' => 'OpenAI 性价比款，128K 上下文，支持视觉、函数调用、JSON 模式。',
                'provider_type' => 'openai_compatible',
                'base_url' => 'https://api.openai.com/v1/chat/completions',
                'model' => 'gpt-4o-mini',
                'reasoning_effort' => '',
                'capabilities' => self::buildCaps([
                    'input' => ['image' => true, 'file_text' => true],
                    'features' => ['function_calling' => true, 'json_mode' => true, 'streaming' => true],
                    'limits' => ['context_window' => 128000, 'max_output_tokens' => 16384, 'max_image_input' => 10, 'max_image_size_mb' => 20],
                ]),
            ],
            'o1' => [
                'label' => 'OpenAI o1',
                'icon' => '🧠',
                'description' => 'OpenAI 推理模型，深度思考能力强，不支持函数调用。',
                'provider_type' => 'openai_compatible',
                'base_url' => 'https://api.openai.com/v1/chat/completions',
                'model' => 'o1',
                'reasoning_effort' => 'medium',
                'capabilities' => self::buildCaps([
                    'input' => ['image' => true, 'file_text' => true],
                    'features' => ['streaming' => false, 'reasoning' => true],
                    'limits' => ['context_window' => 200000, 'max_output_tokens' => 100000],
                ]),
            ],
            'o3-mini' => [
                'label' => 'OpenAI o3-mini',
                'icon' => '🧠',
                'description' => 'OpenAI 轻量推理模型，速度快、推理质量高。',
                'provider_type' => 'openai_compatible',
                'base_url' => 'https://api.openai.com/v1/chat/completions',
                'model' => 'o3-mini',
                'reasoning_effort' => 'medium',
                'capabilities' => self::buildCaps([
                    'input' => ['file_text' => true],
                    'features' => ['streaming' => true, 'reasoning' => true, 'function_calling' => true],
                    'limits' => ['context_window' => 200000, 'max_output_tokens' => 100000],
                ]),
            ],
            'deepseek-v3' => [
                'label' => 'DeepSeek V3',
                'icon' => '🐳',
                'description' => 'DeepSeek 通用对话模型，64K 上下文，支持函数调用与 JSON 模式。',
                'provider_type' => 'deepseek',
                'base_url' => 'https://api.deepseek.com/chat/completions',
                'model' => 'deepseek-chat',
                'reasoning_effort' => '',
                'capabilities' => self::buildCaps([
                    'input' => ['file_text' => true],
                    'features' => ['function_calling' => true, 'json_mode' => true, 'streaming' => true, 'prompt_caching' => true],
                    'limits' => ['context_window' => 65536, 'max_output_tokens' => 8192],
                ]),
            ],
            'deepseek-r1' => [
                'label' => 'DeepSeek R1',
                'icon' => '🧠',
                'description' => 'DeepSeek 推理模型，输出推理思考过程。',
                'provider_type' => 'deepseek',
                'base_url' => 'https://api.deepseek.com/chat/completions',
                'model' => 'deepseek-reasoner',
                'reasoning_effort' => 'max',
                'capabilities' => self::buildCaps([
                    'input' => ['file_text' => true],
                    'features' => ['reasoning' => true, 'streaming' => true, 'prompt_caching' => true],
                    'limits' => ['context_window' => 65536, 'max_output_tokens' => 8192],
                ]),
            ],
            'openrouter-gpt-5-2' => [
                'label' => 'OpenRouter GPT-5.2',
                'icon' => 'OR',
                'description' => 'OpenRouter 官方 Chat Completions 端点，模型 ID 使用厂商前缀。',
                'provider_type' => 'openrouter',
                'base_url' => 'https://openrouter.ai/api/v1/chat/completions',
                'model' => 'openai/gpt-5.2',
                'reasoning_effort' => 'medium',
                'extra_params' => '{}',
                'extra_headers' => json_encode([
                    'HTTP-Referer' => self::defaultReferer(),
                    'X-OpenRouter-Title' => 'SXXK Chat',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'capabilities' => self::buildCaps([
                    'input' => ['image' => true, 'file_text' => true],
                    'features' => ['streaming' => true, 'reasoning' => true, 'function_calling' => true, 'json_mode' => true],
                    'limits' => ['context_window' => 400000, 'max_output_tokens' => 128000, 'max_image_input' => 10, 'max_image_size_mb' => 20],
                ]),
            ],
            'claude-3-5-sonnet' => [
                'label' => 'Claude 3.5 Sonnet',
                'icon' => '🟣',
                'description' => 'Anthropic 旗舰款，200K 上下文，支持视觉与函数调用。需中转支持 OpenAI 协议。',
                'provider_type' => 'openrouter',
                'base_url' => 'https://openrouter.ai/api/v1/chat/completions',
                'model' => 'anthropic/claude-3.5-sonnet',
                'reasoning_effort' => '',
                'extra_headers' => json_encode([
                    'HTTP-Referer' => self::defaultReferer(),
                    'X-OpenRouter-Title' => 'SXXK Chat',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'capabilities' => self::buildCaps([
                    'input' => ['image' => true, 'file_text' => true],
                    'features' => ['function_calling' => true, 'streaming' => true, 'prompt_caching' => true],
                    'limits' => ['context_window' => 200000, 'max_output_tokens' => 8192, 'max_image_input' => 20, 'max_image_size_mb' => 5],
                ]),
            ],
            'gemini-2-flash' => [
                'label' => 'Gemini 2.0 Flash',
                'icon' => '🌟',
                'description' => 'Google Gemini 多模态，1M 上下文，速度快。需中转支持 OpenAI 协议。',
                'provider_type' => 'openrouter',
                'base_url' => 'https://openrouter.ai/api/v1/chat/completions',
                'model' => 'google/gemini-2.0-flash-001',
                'reasoning_effort' => '',
                'extra_headers' => json_encode([
                    'HTTP-Referer' => self::defaultReferer(),
                    'X-OpenRouter-Title' => 'SXXK Chat',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'capabilities' => self::buildCaps([
                    'input' => ['image' => true, 'file_text' => true],
                    'features' => ['function_calling' => true, 'json_mode' => true, 'streaming' => true],
                    'limits' => ['context_window' => 1000000, 'max_output_tokens' => 8192, 'max_image_input' => 16, 'max_image_size_mb' => 20],
                ]),
            ],
            'qwen-vl-max' => [
                'label' => 'Qwen2.5-VL Max',
                'icon' => '🇨🇳',
                'description' => '阿里通义千问视觉版，支持图片理解。',
                'provider_type' => 'openai_compatible',
                'base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1/chat/completions',
                'model' => 'qwen-vl-max',
                'reasoning_effort' => '',
                'capabilities' => self::buildCaps([
                    'input' => ['image' => true, 'file_text' => true],
                    'features' => ['streaming' => true],
                    'limits' => ['context_window' => 32000, 'max_output_tokens' => 4096, 'max_image_input' => 6, 'max_image_size_mb' => 10],
                ]),
            ],
            'glm-4-plus' => [
                'label' => 'GLM-4 Plus',
                'icon' => '🇨🇳',
                'description' => '智谱 GLM-4 Plus，128K 上下文，支持函数调用。',
                'provider_type' => 'openai_compatible',
                'base_url' => 'https://open.bigmodel.cn/api/paas/v4/chat/completions',
                'model' => 'glm-4-plus',
                'reasoning_effort' => '',
                'capabilities' => self::buildCaps([
                    'input' => ['file_text' => true],
                    'features' => ['function_calling' => true, 'json_mode' => true, 'streaming' => true],
                    'limits' => ['context_window' => 128000, 'max_output_tokens' => 4096],
                ]),
            ],
            'dall-e-3' => [
                'label' => 'DALL·E 3 (图像生成)',
                'icon' => '🎨',
                'description' => 'OpenAI 文生图模型。第二阶段后端会路由到 /v1/images/generations。',
                'provider_type' => 'openai_compatible',
                'base_url' => 'https://api.openai.com/v1/images/generations',
                'model' => 'dall-e-3',
                'reasoning_effort' => 'none',
                'capabilities' => self::buildCaps([
                    'output' => ['text' => false, 'image' => true, 'image_api' => 'images_generations'],
                    'features' => ['streaming' => false],
                ]),
            ],
            'flux' => [
                'label' => 'FLUX.1 schnell (图像生成)',
                'icon' => '🎨',
                'description' => 'Black Forest Labs 文生图模型，开源。',
                'provider_type' => 'openai_compatible',
                'base_url' => 'https://api.openrouter.ai/api/v1/images/generations',
                'model' => 'black-forest-labs/flux-1-schnell',
                'reasoning_effort' => 'none',
                'capabilities' => self::buildCaps([
                    'output' => ['text' => false, 'image' => true, 'image_api' => 'images_generations'],
                    'features' => ['streaming' => false],
                ]),
            ],
        ];

        foreach ($list as &$preset) {
            $preset['endpoint_path'] = ChatProviderEndpointResolver::endpointFromLegacy(
                (string)($preset['base_url'] ?? ''),
                is_array($preset['capabilities'] ?? null) ? $preset['capabilities'] : []
            );
            $preset['base_url'] = ChatProviderEndpointResolver::stripKnownEndpoint((string)($preset['base_url'] ?? ''));
            if (isset($preset['capabilities']['output']['image_api'])) {
                unset($preset['capabilities']['output']['image_api']);
            }
        }
        unset($preset);

        return $list;
    }

    /**
     * 通过模型 ID 推断「最像哪个家族」，返回 detected preset key + capabilities + 元数据。
     * 用于后台「自动识别」按钮和保存时的兜底默认值。
     *
     * 返回数组结构同 presets() 单项，加一个 _matched_pattern 调试字段。
     * 找不到时返回 null。
     */
    public static function detect(string $modelId): ?array
    {
        $id = strtolower(trim($modelId));
        if ($id === '') {
            return null;
        }

        // 模式按特异度从高到低排列：图像 > 推理 > 视觉 > 通用
        $patterns = [
            // —— 图像生成 —— //
            '/(^|\b)(dall-?e-?[23])/'           => 'dall-e-3',
            '/(^|\b)gpt[-_ ]?image/'            => 'dall-e-3',
            '/(^|\b)(flux[- ]?1?)/'             => 'flux',
            '/(^|\b)(stable[- ]?diffusion|sdxl|sd3)/' => 'flux',

            // —— 推理模型 —— //
            '/(^|\b)o1(?!\w)/'                  => 'o1',
            '/(^|\b)o3(?!\w)/'                  => 'o3-mini',
            '/(^|\b)o3[- ]?mini/'               => 'o3-mini',
            '/deepseek[- ]?(r1|reasoner)/'      => 'deepseek-r1',
            '/(^|\b)qwq[- ]/'                   => 'deepseek-r1',
            '/openai\/gpt[- ]?5[\._-]?2/'       => 'openrouter-gpt-5-2',
            '/openrouter.*gpt[- ]?5[\._-]?2/'   => 'openrouter-gpt-5-2',

            // —— 视觉多模态 —— //
            '/qwen.*[- ]?vl/'                   => 'qwen-vl-max',
            '/glm[- ]?4v/'                      => 'qwen-vl-max',
            '/gemini[- ]?2/'                    => 'gemini-2-flash',
            '/gemini[- ]?1\.5/'                 => 'gemini-2-flash',

            // —— GPT 系列 —— //
            '/gpt[- ]?4o[- ]?mini/'             => 'gpt-4o-mini',
            '/gpt[- ]?4o/'                      => 'gpt-4o',
            '/gpt[- ]?4[- ]?turbo/'             => 'gpt-4o',
            '/gpt[- ]?4(?!\w)/'                 => 'gpt-4o',

            // —— Claude 系列 —— //
            '/claude[- ]?3[\.-]?7[- ]?sonnet/'  => 'claude-3-5-sonnet',
            '/claude[- ]?3[\.-]?5[- ]?sonnet/'  => 'claude-3-5-sonnet',
            '/claude[- ]?3[- ]?(opus|sonnet|haiku)/' => 'claude-3-5-sonnet',

            // —— DeepSeek 系列 —— //
            '/deepseek[- ]?(v3|chat|coder)/'    => 'deepseek-v3',

            // —— 通义千问 / GLM 文本 —— //
            '/qwen[- ]?(2\.?5|max|plus|turbo|long|coder)/' => 'glm-4-plus',
            '/glm[- ]?4(?!v)/'                  => 'glm-4-plus',
        ];

        $presets = self::presets();
        foreach ($patterns as $pattern => $key) {
            if (preg_match($pattern, $id)) {
                if (!isset($presets[$key])) {
                    continue;
                }
                $hit = $presets[$key];
                $hit['_matched_pattern'] = $pattern;
                $hit['_matched_preset'] = $key;
                // 用户输入的 model 名优先于预设里的 model
                $hit['model'] = $modelId;
                return $hit;
            }
        }
        return null;
    }

    /**
     * 给定 model ID 返回最佳猜测的能力描述符；若无匹配，返回保守默认值。
     */
    public static function defaultsForModel(string $modelId): array
    {
        $hit = self::detect($modelId);
        if ($hit && isset($hit['capabilities']) && is_array($hit['capabilities'])) {
            return self::normalize($hit['capabilities']);
        }
        return self::baseDefaults();
    }

    public static function imageApiMode(array $capabilities): string
    {
        $mode = strtolower(trim((string)($capabilities['output']['image_api'] ?? 'chat_completions')));
        return in_array($mode, ['chat_completions', 'images_generations', 'images_edits', 'responses'], true) ? $mode : 'chat_completions';
    }

    private static function buildCaps(array $partial): array
    {
        return self::deepMerge(self::baseDefaults(), $partial);
    }

    private static function defaultReferer(): string
    {
        return class_exists('AppConfig') ? AppConfig::get('APP_URL', 'http://localhost:8000') : 'http://localhost:8000';
    }
}
