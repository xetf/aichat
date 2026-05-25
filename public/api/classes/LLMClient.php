<?php
/**
 * @file LLMClient.php
 * @brief DeepSeek 大模型客户端 - 通过 DeepSeek 官方 API（OpenAI 兼容格式）调用
 *        支持四种场景：概念探索JSON生成、深度解析文本生成、追问多轮对话、学习路径规划对话
 *        内置思考模式控制、Markdown清洗、JSON验证机制
 *        所有错误均被捕获，绝不抛出导致 PHP 500 崩溃的异常
 * @author Marx-Nexus Team
 * @version 3.1.0
 *
 * 变更历史：
 * - v1.0.0: 基于 OpenRouter 中转 API
 * - v2.0.0: 迁移至环境变量读取密钥
 * - v3.0.0: 切换为 DeepSeek 官方 API，支持思考模式控制
 * - v3.1.0: 提供商配置动态化 — 优先从 DB 读取，extra_params/extra_headers 按需合并 ✅ 当前版本
 *
 * @example
 * require_once 'config.php';
 * require_once 'classes/LLMClient.php';
 * $client = LLMClient::getInstance();
 * $result = $client->generateConceptJSON('商品');
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/PromptService.php';

class LLMClient {
    /** @var LLMClient|null 单例实例 */
    private static $instance = null;

    /**
     * 私有构造函数
     */
    private function __construct() {}

    /**
     * 单例模式获取实例
     *
     * @return LLMClient 全局唯一实例
     */
    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    // ============================================================
    // 公开方法：四种 AI 调用场景
    // ============================================================

    /**
     * 场景1：生成概念 JSON 数据（概念探索）
     * 调用 AI 生成概念的学术释义和 2-3 个分支方向，要求返回纯 JSON
     *
     * @param string $concept 概念名称（如"商品"）
     * @return array ['status'=>'success', 'data'=>[...]] 或 ['status'=>'error', 'message'=>'...']
     */
    public function generateConceptJSON(string $concept, string $chain = '', string $reason = ''): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置，请在 .env 中设置 DEEPSEEK_API_KEY');
            }

            $systemPrompt = PromptService::get('concept.system');
            $userPrompt = PromptService::get('concept.user', ['concept' => $concept]);
            if ($chain !== '') {
                $parts = explode(',', $chain);
                $parent = end($parts);
                $chainDisplay = str_replace(',', ' → ', $chain) . ' → 【' . $concept . '】';
                $userPrompt .= "\n\n【推演路径上下文（仅供学科语境定位，不改变解释对象）】\n路径：{$chainDisplay}";
                if ($reason !== '') {
                    $userPrompt .= "\n从「{$parent}」引出「{$concept}」的原因：{$reason}";
                }
                $userPrompt .= "\n\n要求：先用约60字精确解释「{$concept}」本身的含义与地位；然后再用1-2句话说明为什么从「{$parent}」会推演到「{$concept}」、二者的承接关系。两部分合并写入 base_explanation 字段。分支方向应延续该路径的学科脉络。";
            }

            $response = $this->sendRequest($systemPrompt, $userPrompt);

            if ($this->isError($response)) {
                return $response;
            }

            // 清洗 Markdown 标记并解析 JSON
            $cleanedResponse = $this->cleanMarkdown($response);
            $data = json_decode($cleanedResponse, true);

            if ($data === null) {
                return $this->makeError(
                    'AI 返回的 JSON 解析失败，原始内容: '
                    . $this->safeSubstr($cleanedResponse, 0, 200)
                    . ' - 错误: ' . json_last_error_msg()
                );
            }

            return ['status' => 'success', 'data' => $data];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    /**
     * 场景2：生成通俗大白话深度解析
     * 调用 AI 用生活化语言深度解释概念
     *
     * @param string $concept 概念名称（如"剩余价值"）
     * @return array ['status'=>'success', 'data'=>'...'] 或 ['status'=>'error', 'message'=>'...']
     */
    public function generateDeepExplanation(string $concept, string $chain = ''): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置，请在 .env 中设置 DEEPSEEK_API_KEY');
            }

            $systemPrompt = PromptService::get('deep_parse.system');
            $userPrompt = PromptService::get('deep_parse.user', ['concept' => $concept]);
            if ($chain !== '') {
                $chainDisplay = str_replace(',', ' → ', $chain) . ' → ' . $concept;
                $userPrompt .= "\n\n推演路径：{$chainDisplay}\n\n请从路径起点「" . explode(',', $chain)[0] . "」开始，沿着这条推演链逐步讲清每个概念之间的因果递进关系，最终落到「{$concept}」上。整篇解析应该是一条完整的思维故事线，而不是孤立地解释「{$concept}」。";
            }

            $response = $this->sendRequest($systemPrompt, $userPrompt);

            if ($this->isError($response)) {
                return $response;
            }

            return ['status' => 'success', 'data' => $response];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    public function streamDeepExplanation(string $concept, string $chain, callable $onDelta, array $options = []): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置，请在 .env 中设置 DEEPSEEK_API_KEY');
            }

            $systemPrompt = PromptService::get('deep_parse.system');
            $userPrompt = PromptService::get('deep_parse.user', ['concept' => $concept]);
            if ($chain !== '') {
                $chainDisplay = str_replace(',', ' → ', $chain) . ' → ' . $concept;
                $userPrompt .= "\n\n推演路径：{$chainDisplay}\n\n请从路径起点「" . explode(',', $chain)[0] . "」开始，沿着这条推演链逐步讲清每个概念之间的因果递进关系，最终落到「{$concept}」上。整篇解析应该是一条完整的思维故事线，而不是孤立地解释「{$concept}」。";
            }

            return $this->streamRequest($systemPrompt, $userPrompt, $onDelta, $options);
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    /**
     * 场景3：生成追问回复（多轮对话）
     * 携带历史对话上下文，让 AI 有记忆地回复
     *
     * @param string $concept   当前讨论的概念名称
     * @param array  $messages 历史消息数组 [['role'=>'user', 'content'=>'...'], ...]
     * @return array ['status'=>'success', 'data'=>'...'] 或 ['status'=>'error', 'message'=>'...']
     */
    public function generateQNAReply(string $concept, array $messages): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置，请在 .env 中设置 DEEPSEEK_API_KEY');
            }

            $systemContent = PromptService::get('qna.system', ['concept' => $concept]);

            // system prompt 接在最前面
            $fullMessages = array_merge(
                [['role' => 'system', 'content' => $systemContent]],
                $messages
            );

            $response = $this->sendMessagesRequest($fullMessages);

            if ($this->isError($response)) {
                return $response;
            }

            return ['status' => 'success', 'data' => $response];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    /**
     * 场景3 流式版本：携带历史对话上下文，逐 token 输出追问回复。
     * 与 generateQNAReply 同语义，仅把请求切换为 SSE 流式。
     *
     * @param string   $concept   当前讨论的概念名称
     * @param array    $messages  历史消息（不含 system，由本方法注入）
     * @param callable $onDelta   function(string $deltaChunk): void 每个 token 触发一次
     * @return array ['status'=>'success', 'data'=>'<完整 reply>'] | ['status'=>'error', 'message'=>'...']
     */
    public function streamQNAReply(string $concept, array $messages, callable $onDelta, array $options = []): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置，请在 .env 中设置 DEEPSEEK_API_KEY');
            }

            $systemContent = PromptService::get('qna.system', ['concept' => $concept]);
            $fullMessages = array_merge(
                [['role' => 'system', 'content' => $systemContent]],
                $messages
            );

            return $this->sendMessagesStreamRequest($fullMessages, $onDelta, $options);
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    // ============================================================
    // 场景5：概念语义关系分析（AI 关系生成）
    // ============================================================

    /**
     * 场景5：为源概念分析它与一组候选概念之间的语义关系
     *
     * 内部行为：
     * 1. 从 ConceptRelationRepository 取"启用"的关系类型列表
     * 2. 拼接 `{relation_types_enum}` 变量注入 system prompt
     * 3. 发送 system + user prompt 给 LLM
     * 4. 清洗 Markdown，解析 JSON 数组
     * 5. 对每条记录做 schema 校验：target 必须在候选集内、type 必须在启用枚举内、
     *    排除自环、confidence clamp 到 [0,1]
     * 6. 返回清洗后的数组；拒绝明细附在 rejected 字段供调试/审计
     *
     * @param string $sourceKeyword      源概念 keyword
     * @param string $sourceExplanation  源概念 base_explanation（AI 参考用）
     * @param array  $candidateKeywords  候选目标概念 keyword 列表（不含源概念）
     * @param int    $maxPerSource       希望 AI 输出的最大条数（会注入 prompt）
     * @return array {
     *   'status' => 'success',
     *   'data'   => [['target_keyword','relation_type','confidence','description'], ...],
     *   'rejected' => [['index','reason',...], ...],
     *   'raw'    => AI 原始文本（调试用）
     * } 或 ['status'=>'error', 'message'=>'...']
     */
    public function generateRelationsJSON(
        string $sourceKeyword,
        string $sourceExplanation,
        array $candidateKeywords,
        int $maxPerSource = 10
    ): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置，请在 .env 中设置 DEEPSEEK_API_KEY');
            }

            if ($sourceKeyword === '') {
                return $this->makeError('源概念不能为空');
            }

            // 1. 拉取启用的关系类型
            require_once __DIR__ . '/ConceptRelationRepository.php';
            $repo = new ConceptRelationRepository();
            $enabledTypes = $repo->listTypes(true);
            if (empty($enabledTypes)) {
                return $this->makeError('当前没有启用的关系类型，请在"关系类型字典"页启用至少一个后再试');
            }

            $validTypeKeys = [];
            $enumLines = [];
            foreach ($enabledTypes as $t) {
                $validTypeKeys[] = $t['type_key'];
                $dirLabel = ((int)$t['is_directed'] === 1) ? '有向' : '无向';
                $desc = trim((string)($t['description'] ?? ''));
                $enumLines[] = sprintf(
                    '- %s · %s（%s）：%s',
                    $t['type_key'],
                    $t['label'],
                    $dirLabel,
                    $desc !== '' ? $desc : '（无描述）'
                );
            }
            $enumText = implode("\n", $enumLines);

            // 2. 整理候选列表（排除自身、去重、去空）
            $candidates = [];
            foreach ($candidateKeywords as $k) {
                $k = trim((string)$k);
                if ($k === '' || $k === $sourceKeyword) continue;
                $candidates[$k] = true;
            }
            $candidates = array_keys($candidates);
            if (empty($candidates)) {
                return $this->makeError('排除源概念自身后，候选列表为空');
            }

            $candidatesText = '- ' . implode("\n- ", $candidates);

            // 3. 构建 prompt
            $systemPrompt = PromptService::get('relation.system', [
                'relation_types_enum' => $enumText,
                'max_per_source'      => (string)$maxPerSource,
            ]);
            $userPrompt = PromptService::get('relation.user', [
                'source_concept'     => $sourceKeyword,
                'source_explanation' => $sourceExplanation !== '' ? $sourceExplanation : '（无）',
                'candidates'         => $candidatesText,
            ]);

            // 4. 调 LLM
            $response = $this->sendRequest($systemPrompt, $userPrompt);
            if ($this->isError($response)) {
                return $response;
            }

            // 5. 清洗 + 解析
            $cleaned = $this->cleanJsonArrayMarkdown($response);
            $data = json_decode($cleaned, true);
            if (!is_array($data)) {
                return $this->makeError(
                    'AI 返回的 JSON 数组解析失败，原始内容: '
                    . $this->safeSubstr($cleaned, 0, 200)
                    . ' - 错误: ' . json_last_error_msg()
                );
            }

            // 6. Schema 校验每条
            $candidateSet = array_flip($candidates);
            $typeSet = array_flip($validTypeKeys);
            $valid = [];
            $rejected = [];
            foreach ($data as $idx => $item) {
                if (!is_array($item)) {
                    $rejected[] = ['index' => $idx, 'reason' => '非对象'];
                    continue;
                }
                $target = trim((string)($item['target_keyword'] ?? ''));
                $type   = trim((string)($item['relation_type'] ?? ''));
                $conf   = (float)($item['confidence'] ?? 0);
                $desc   = trim((string)($item['description'] ?? ''));

                if ($target === '') {
                    $rejected[] = ['index' => $idx, 'reason' => 'target_keyword 为空'];
                    continue;
                }
                if ($target === $sourceKeyword) {
                    $rejected[] = ['index' => $idx, 'reason' => '自环（target === source）', 'target' => $target];
                    continue;
                }
                if (!isset($candidateSet[$target])) {
                    $rejected[] = ['index' => $idx, 'reason' => 'target 不在候选集内', 'target' => $target];
                    continue;
                }
                if (!isset($typeSet[$type])) {
                    $rejected[] = ['index' => $idx, 'reason' => 'relation_type 不在启用枚举内', 'type' => $type];
                    continue;
                }
                if ($conf < 0) $conf = 0.0;
                if ($conf > 1) $conf = 1.0;

                $valid[] = [
                    'target_keyword' => $target,
                    'relation_type'  => $type,
                    'confidence'     => $conf,
                    'description'    => $desc,
                ];
            }

            return [
                'status'   => 'success',
                'data'     => $valid,
                'rejected' => $rejected,
                'raw'      => $response,
            ];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    // ============================================================
    // 场景4：学习路径规划对话
    // ============================================================

    /**
     * 场景4：学习路径规划对话（多轮商讨）
     * 携带完整对话历史，AI 作为学习规划师与用户交互。
     * 首轮生成初始路线，后续轮次支持调整/精简/修改。
     * 当 AI 返回含 path_data 的 JSON 时表示已准备好可确认的方案。
     *
     * @param array  $messages 历史消息数组 [['role'=>'user|assistant', 'content'=>'...'], ...]
     * @param string $contextKeyword 可选：用户当前正在学习的概念（作为规划上下文）
     * @return array ['status'=>'success', 'data'=>['reply'=>'...', 'path_data'=>[...]|null]] 或 error
     */
    public function generatePathChat(array $messages, string $contextKeyword = '', string $mode = 'standard', array $sourcePath = []): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置');
            }

            $mode = $mode === 'ultra_detail' ? 'ultra_detail' : 'standard';
            $systemContent = $this->buildPathSystemPrompt($contextKeyword, $mode, $sourcePath);
            $fullMessages = array_merge(
                [['role' => 'system', 'content' => $systemContent]],
                $messages
            );

            $response = $this->sendMessagesRequest($fullMessages);

            if ($this->isError($response)) {
                return $response;
            }

            $pathData = $this->extractPathData($response, $mode);

            if ($pathData === null && $this->looksLikeConfirmationRequest($response)) {
                $confirmMessages = array_merge($fullMessages, [
                    ['role' => 'assistant', 'content' => $response],
                    ['role' => 'user', 'content' => PromptService::get('learning_path.auto_confirm')],
                ]);
                $confirmResponse = $this->sendMessagesRequest($confirmMessages);
                if (!$this->isError($confirmResponse)) {
                    $confirmPathData = $this->extractPathData($confirmResponse, $mode);
                    if ($confirmPathData !== null) {
                        $response = $confirmResponse;
                        $pathData = $confirmPathData;
                    }
                }
            }

            $reply = $this->stripPathJson($response);

            return [
                'status' => 'success',
                'data' => ['reply' => $reply, 'path_data' => $pathData]
            ];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    /**
     * 学习路径规划 - 流式版本
     *
     * 与 generatePathChat 同语义，但通过 SSE 逐 token 输出。
     * 流式过程中持续尝试提取 <path_json>，一旦匹配到完整块立即触发 $onPathExtracted 回调，
     * 调用方可以在那时把 path_data 落库（保证即使后续被中断，path_data 不丢）。
     *
     * 中断处理：
     * - $onDelta 内部 throw 异常（例如 GRACE 超时） → sendMessagesStreamRequest 捕获后终止 cURL，
     *   本方法返回 status='partial' 并附带累积的 reply / path_data，调用方按"半成功"处理。
     *
     * @param array         $messages         历史消息（不含 system）
     * @param string        $contextKeyword   可选：当前学习概念
     * @param string        $mode             'standard' | 'ultra_detail'
     * @param array         $sourcePath       超详细规划的原路径
     * @param callable      $onDelta          function(string $deltaChunk): void 每个 token 触发一次
     * @param callable|null $onPathExtracted  function(array $pathData): void path_json 完整解析时触发一次
     * @return array  ['status' => 'success'|'partial'|'error', 'data' => ['reply', 'path_data', 'full_text'], 'message' => ?]
     */
    public function streamPathChat(
        array $messages,
        string $contextKeyword,
        string $mode,
        array $sourcePath,
        callable $onDelta,
        ?callable $onPathExtracted = null
    ): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置');
            }

            $mode = $mode === 'ultra_detail' ? 'ultra_detail' : 'standard';
            $systemContent = $this->buildPathSystemPrompt($contextKeyword, $mode, $sourcePath);
            $fullMessages = array_merge(
                [['role' => 'system', 'content' => $systemContent]],
                $messages
            );

            $accumulated = '';
            $extracted = false;
            $extractedData = null;
            $self = $this;

            $deltaHandler = function (string $delta) use (
                &$accumulated, &$extracted, &$extractedData, $onDelta, $onPathExtracted, $mode, $self
            ): void {
                $accumulated .= $delta;
                // 上层 callback：推 SSE / GRACE 检查（内部可 throw 中止）
                $onDelta($delta);

                // 实时 path_json 提取：只触发一次
                if (!$extracted) {
                    $partial = $self->extractPathDataPublic($accumulated, $mode);
                    if ($partial !== null) {
                        $extracted = true;
                        $extractedData = $partial;
                        if ($onPathExtracted !== null) {
                            try { $onPathExtracted($partial); } catch (\Throwable $e) {
                                AppLogger::warning('PATH_STREAM_EXTRACT_CB_FAIL', ['msg' => $e->getMessage()]);
                            }
                        }
                    }
                }
            };

            $response = $this->sendMessagesStreamRequest($fullMessages, $deltaHandler);

            if ($this->isError($response)) {
                // stream 被中断（onDelta throw 或网络错误）。如果累积文本里仍含 path_json 就再试一次。
                if (!$extracted && $accumulated !== '') {
                    $extractedData = $this->extractPathData($accumulated, $mode);
                }
                return [
                    'status'  => 'partial',
                    'message' => $response['message'] ?? 'stream interrupted',
                    'data'    => [
                        'reply'     => $this->stripPathJson($accumulated),
                        'path_data' => $extractedData,
                        'full_text' => $accumulated,
                    ],
                ];
            }

            $fullText = (string)$response['data'];
            if (!$extracted) {
                $extractedData = $this->extractPathData($fullText, $mode);
            }

            // 自动确认：模型只发了"是否需要我生成？"这种确认请求时，后台补一条 user 确认再来一轮
            if ($extractedData === null && $this->looksLikeConfirmationRequest($fullText)) {
                $confirmMessages = array_merge($fullMessages, [
                    ['role' => 'assistant', 'content' => $fullText],
                    ['role' => 'user', 'content' => PromptService::get('learning_path.auto_confirm')],
                ]);
                $confirmFullText = '';
                $confirmResponse = $this->sendMessagesStreamRequest(
                    $confirmMessages,
                    function (string $delta) use (&$confirmFullText, $onDelta): void {
                        $confirmFullText .= $delta;
                        $onDelta($delta);
                    }
                );
                if (!$this->isError($confirmResponse)) {
                    $confirmPath = $this->extractPathData($confirmResponse['data'], $mode);
                    if ($confirmPath !== null) {
                        $extractedData = $confirmPath;
                        $fullText = (string)$confirmResponse['data'];
                        if ($onPathExtracted !== null) {
                            try { $onPathExtracted($confirmPath); } catch (\Throwable $e) {}
                        }
                    }
                }
            }

            return [
                'status' => 'success',
                'data'   => [
                    'reply'     => $this->stripPathJson($fullText),
                    'path_data' => $extractedData,
                    'full_text' => $fullText,
                ],
            ];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    /**
     * 公开包装版的 extractPathData：仅供 streamPathChat 内部 closure 通过 $self 调用，
     * 避免 PHP 7 闭包内 $this->privateMethod 的可见性争议（部分版本工具链 lint 不通过）。
     */
    public function extractPathDataPublic(string $text, string $mode = 'standard') {
        return $this->extractPathData($text, $mode);
    }

    public function generateLearningConceptJSON(array $variables): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置');
            }

            $systemPrompt = PromptService::get('learning_concept.system');
            $userPrompt = PromptService::get('learning_concept.user', $variables);
            $response = $this->sendRequest($systemPrompt, $userPrompt);

            if ($this->isError($response)) {
                return $response;
            }

            $data = json_decode($this->cleanMarkdown($response), true);
            if (!is_array($data) || empty($data['base_explanation'])) {
                return $this->makeError('AI 返回的学习概念 JSON 解析失败');
            }

            return ['status' => 'success', 'data' => $data];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    public function generateLearningConceptDeep(array $variables): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置');
            }

            $response = $this->sendRequest(
                '你是一个严谨的学习路径概念讲解器。必须始终围绕用户给出的学习路径上下文回答。',
                PromptService::get('learning_concept.deep', $variables)
            );

            if ($this->isError($response)) {
                return $response;
            }

            return ['status' => 'success', 'data' => $response];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    public function streamLearningConceptDeep(array $variables, callable $onDelta, array $options = []): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置');
            }

            return $this->streamRequest(
                '你是一个严谨的学习路径概念讲解器。必须始终围绕用户给出的学习路径上下文回答。',
                PromptService::get('learning_concept.deep', $variables),
                $onDelta,
                $options
            );
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    public function generateLearningConceptQNA(array $variables, array $messages): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置');
            }

            $fullMessages = array_merge(
                [['role' => 'system', 'content' => PromptService::get('learning_concept.qna', $variables)]],
                $messages
            );
            $response = $this->sendMessagesRequest($fullMessages);

            if ($this->isError($response)) {
                return $response;
            }

            return ['status' => 'success', 'data' => $response];
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    /**
     * 学习路径概念追问 - 流式版本。语义同 generateLearningConceptQNA，
     * 仅把请求切换为 SSE。
     *
     * @param array    $variables  prompt 变量（路径标题、目标、上下概念等）
     * @param array    $messages   历史消息（不含 system）
     * @param callable $onDelta    function(string $deltaChunk): void
     * @return array ['status'=>'success', 'data'=>'<完整 reply>'] | error
     */
    public function streamLearningConceptQNA(array $variables, array $messages, callable $onDelta, array $options = []): array {
        try {
            $apiKey = getApiKey();
            if (empty($apiKey)) {
                return $this->makeError('API 密钥未配置');
            }

            $fullMessages = array_merge(
                [['role' => 'system', 'content' => PromptService::get('learning_concept.qna', $variables)]],
                $messages
            );
            return $this->sendMessagesStreamRequest($fullMessages, $onDelta, $options);
        } catch (\Throwable $e) {
            return $this->makeError('大模型连接失败或超时：' . $e->getMessage());
        }
    }

    /**
     * 构建学习路径规划的系统提示词
     *
     * @param string $contextKeyword 当前概念（可选上下文）
     * @return string 系统提示词
     */
    private function buildPathSystemPrompt(string $contextKeyword, string $mode = 'standard', array $sourcePath = []): string {
        $prompt = PromptService::get($mode === 'ultra_detail' ? 'learning_path.ultra_detail.system' : 'learning_path.system');

        if ($contextKeyword) {
            $prompt .= "\n\n" . PromptService::get('learning_path.context', [
                'context_keyword' => $contextKeyword
            ]);
        }

        if ($mode === 'ultra_detail' && !empty($sourcePath)) {
            $prompt .= "\n\n" . PromptService::get('learning_path.ultra_detail.source', [
                'source_title' => $sourcePath['title'] ?? '',
                'source_goal' => $sourcePath['goal'] ?? '',
                'source_estimated_time' => $sourcePath['estimated_time'] ?? '',
                'source_items' => $this->formatPathItemsForPrompt($sourcePath['items'] ?? []),
            ]);
        }

        return $prompt;
    }

    /**
     * 从 AI 回复中提取 <path_json> 结构化数据
     */
    private function extractPathData(string $text, string $mode = 'standard') {
        if (preg_match('#<path_json>(.*?)</path_json>#si', trim($text), $matches)) {
            $data = json_decode(trim($matches[1]), true);
            if (isset($data['items']) && is_array($data['items'])) {
                return $this->normalizePathData($data, $mode);
            }
        }
        return null;
    }

    private function normalizePathData(array $data, string $mode): array {
        $maxItems = $mode === 'ultra_detail' ? 100 : 20;
        $items = array_slice($data['items'] ?? [], 0, $maxItems);
        $normalizedItems = [];

        foreach ($items as $index => $item) {
            $keyword = trim((string)($item['keyword'] ?? ''));
            if ($keyword === '') {
                continue;
            }
            $normalizedItems[] = [
                'order' => count($normalizedItems) + 1,
                'keyword' => $keyword,
                'reason' => trim((string)($item['reason'] ?? '')),
            ];
        }

        $data['items'] = $normalizedItems;

        if ($mode === 'ultra_detail') {
            $data['path_type'] = 'ultra_detail';
        }

        return $data;
    }

    private function looksLikeConfirmationRequest(string $text): bool {
        $clean = $this->safeLower(trim($text));
        if ($clean === '') {
            return false;
        }

        $hasConfirmWord = preg_match('/确认|同意|继续|是否|回复|confirm|continue/i', $clean) === 1;
        $hasPathWord = preg_match('/学习路径|学习路线|规划|路线|path_json|json|方案/i', $clean) === 1;

        return $hasConfirmWord && $hasPathWord;
    }

    private function formatPathItemsForPrompt(array $items): string {
        $lines = [];
        foreach ($items as $index => $item) {
            $keyword = trim((string)($item['keyword'] ?? ''));
            if ($keyword === '') {
                continue;
            }
            $reason = trim((string)($item['reason'] ?? ''));
            $line = ($index + 1) . '. ' . $keyword;
            if ($reason !== '') {
                $line .= '：' . $reason;
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * 去除回复中的 <path_json> 标签和 JSON 块，保留纯文本对话内容
     */
    private function stripPathJson(string $text): string {
        $result = preg_replace('#<path_json>.*?</path_json>#si', '', $text);
        return trim(preg_replace('#\{[\s\S]*?"items"[\s\S]*?\}#s', '', $result));
    }

    // ============================================================
    // 私有方法：请求构建与发送
    // ============================================================

    /**
     * 发送双参数请求（system + user prompt）
     *
     * @param string $systemPrompt 系统提示词
     * @param string $userPrompt   用户输入
     * @return string|array AI 文本内容或错误数组
     */
    private function sendRequest(string $systemPrompt, string $userPrompt) {
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user',   'content' => $userPrompt]
        ];
        return $this->sendMessagesRequest($messages);
    }

    private function streamRequest(string $systemPrompt, string $userPrompt, callable $onDelta, array $options = []): array {
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user',   'content' => $userPrompt]
        ];
        return $this->sendMessagesStreamRequest($messages, $onDelta, $options);
    }

    /**
     * 流式请求底层实现。
     *
     * @param array    $messages 完整消息（含 system）
     * @param callable $onDelta  正文 token 回调 fn(string $delta): void
     * @param array    $options  可选：
     *   - 'reasoning_enabled' (bool) 是否启用深度思考。开启时若 provider.reasoning_effort
     *      非空且非 'none'，会向 body 注入 reasoning_effort 字段。
     *   - 'on_thinking' (callable) 思考 token 回调 fn(string $delta): void。
     * @return array ['status'=>'success','data'=>'<正文>','reasoning'=>'<思考全文>'] | error
     */
    private function sendMessagesStreamRequest(array $messages, callable $onDelta, array $options = []): array {
        try {
            set_time_limit(AppConfig::int('API_TIMEOUT_SECONDS', 300) + 30);

            $reasoningEnabled = !empty($options['reasoning_enabled']);
            $onThinking = (isset($options['on_thinking']) && is_callable($options['on_thinking']))
                ? $options['on_thinking'] : null;

            $provider = getActiveProvider();
            $providerEffort = isset($provider['reasoning_effort']) ? trim((string)$provider['reasoning_effort']) : '';

            $requestBody = array_merge([
                'model'    => $provider['model'],
                'messages' => $messages,
            ], $provider['extra_params'], [
                'stream' => true,
            ]);

            // 注入 reasoning_effort：仅当本次开启 + 提供商配置非空非 none
            if ($reasoningEnabled && $providerEffort !== '' && strcasecmp($providerEffort, 'none') !== 0) {
                $requestBody['reasoning_effort'] = $providerEffort;
                // 与 reasoning_effort 互斥：某些提供商（如智谱 GLM）会报
                // "thinking options type cannot be disabled when reasoning_effort is set"
                // 因此当注入 reasoning_effort 时，移除 extra_params 默认带的 thinking 字段，
                // 让提供商按 reasoning_effort 决定推理强度。
                unset($requestBody['thinking']);
            }

            $jsonData = json_encode($requestBody, JSON_UNESCAPED_UNICODE);
            if ($jsonData === false) {
                return $this->makeError('请求体 JSON 编码失败');
            }

            $ch = curl_init($provider['base_url']);
            if ($ch === false) {
                return $this->makeError('cURL 初始化失败，请检查 PHP 是否启用 curl 扩展');
            }

            $sslVerify = AppConfig::bool('SSL_VERIFY', true);
            $extraHdrs = [];
            foreach (($provider['extra_headers'] ?? []) as $hk => $hv) {
                if ((string)$hv !== '') {
                    $extraHdrs[] = $hk . ': ' . $hv;
                }
            }
            $httpHeaders = array_merge(
                ['Authorization: Bearer ' . $provider['api_key'], 'Content-Type: application/json', 'Accept: text/event-stream'],
                $extraHdrs
            );

            $buffer = '';
            $fullContent = '';
            $fullReasoning = '';
            $streamError = null;
            $rawResponse = '';

            $writeFn = function ($ch, string $chunk) use (&$buffer, &$fullContent, &$fullReasoning, &$streamError, &$rawResponse, $onDelta, $onThinking): int {
                if (strlen($rawResponse) < 4000) {
                    $rawResponse .= substr($chunk, 0, 4000 - strlen($rawResponse));
                }

                $buffer .= str_replace("\r\n", "\n", $chunk);
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);

                    if ($line === '' || substr($line, 0, 5) !== 'data:') {
                        continue;
                    }

                    $payload = trim(substr($line, 5));
                    if ($payload === '' || $payload === '[DONE]') {
                        continue;
                    }

                    $data = json_decode($payload, true);
                    if (!is_array($data)) {
                        continue;
                    }

                    if (isset($data['error'])) {
                        $providerMsg = $data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE);
                        $streamError = 'AI API 错误: ' . $providerMsg;
                        return 0;
                    }

                    // 思考增量：兼容多家提供商命名
                    //   DeepSeek-R1: choices[0].delta.reasoning_content
                    //   OpenRouter / 部分中转: choices[0].delta.reasoning（可能是 string 或 {content:string}）
                    $thinkingDelta = '';
                    if (isset($data['choices'][0]['delta']['reasoning_content'])) {
                        $thinkingDelta = (string)$data['choices'][0]['delta']['reasoning_content'];
                    } elseif (isset($data['choices'][0]['delta']['reasoning'])) {
                        $r = $data['choices'][0]['delta']['reasoning'];
                        if (is_string($r)) {
                            $thinkingDelta = $r;
                        } elseif (is_array($r) && isset($r['content'])) {
                            $thinkingDelta = (string)$r['content'];
                        }
                    }
                    if ($thinkingDelta !== '') {
                        $fullReasoning .= $thinkingDelta;
                        if ($onThinking) {
                            try {
                                $onThinking($thinkingDelta);
                            } catch (\Throwable $e) {
                                $streamError = '流式输出失败：' . $e->getMessage();
                                return 0;
                            }
                        }
                    }

                    $delta = $data['choices'][0]['delta']['content']
                        ?? $data['choices'][0]['message']['content']
                        ?? $data['choices'][0]['text']
                        ?? '';

                    if ($delta !== '') {
                        try {
                            $fullContent .= (string)$delta;
                            $onDelta((string)$delta);
                        } catch (\Throwable $e) {
                            $streamError = '流式输出失败：' . $e->getMessage();
                            return 0;
                        }
                    }
                }

                return strlen($chunk);
            };

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $jsonData,
                CURLOPT_TIMEOUT        => AppConfig::int('API_TIMEOUT_SECONDS', 300),
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER     => $httpHeaders,
                CURLOPT_SSL_VERIFYPEER => $sslVerify,
                CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_WRITEFUNCTION  => $writeFn,
            ]);

            $ok        = curl_exec($ch);
            $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);

            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }

            if ($streamError !== null) {
                return $this->makeError($streamError);
            }

            if ($curlError || $ok === false) {
                $errorMsg = $curlError ?: ('cURL 执行失败 (errno=' . $curlErrno . ')');
                return $this->makeError('网络连接失败：' . $errorMsg);
            }

            if ($httpCode === 401) {
                return $this->makeError('API 密钥无效或已过期，请检查 AI 提供商配置');
            }
            if ($httpCode === 429) {
                return $this->makeError('请求过于频繁，请稍后再试（API 限流）');
            }
            if ($httpCode === 400) {
                return $this->makeError('API 参数错误: ' . $this->safeSubstr($rawResponse, 0, 500));
            }
            if ($httpCode !== 200) {
                return $this->makeError('API 请求失败 (HTTP ' . $httpCode . ')：' . $this->safeSubstr($rawResponse, 0, 500));
            }

            if ($fullContent === '') {
                // 仅返回了思考没正文：通常是 reasoning_effort 过高 + 输出被截断；尽量给可诊断信息
                if ($fullReasoning !== '') {
                    return $this->makeError('模型返回了思考内容但没有正式回复，请尝试降低推理强度或关闭深度思考。');
                }
                return $this->makeError('API 流式响应为空');
            }

            return ['status' => 'success', 'data' => $fullContent, 'reasoning' => $fullReasoning];
        } catch (\Throwable $e) {
            return $this->makeError('请求过程发生异常：' . $e->getMessage());
        }
    }

    /**
     * 通用底层 HTTP 请求方法（DeepSeek OpenAI 兼容格式）
     *
     * 请求体结构：
     * {
     *   "model": "deepseek-v4-flash",
     *   "messages": [...],
     *   "thinking": {"type": "disabled"},   ← 非思考模式
     *   "stream": false
     * }
     *
     * @param array $messages 消息数组
     * @return string|array AI 返回的 content 文本，或错误数组
     */
    private function sendMessagesRequest(array $messages, int $timeoutOverride = 0) {
        try {
            $defaultTimeout = AppConfig::int('API_TIMEOUT_SECONDS', 300);
            $effectiveTimeout = $timeoutOverride > 0
                ? min($timeoutOverride, $defaultTimeout)
                : $defaultTimeout;

            // PHP 执行超时放宽到 cURL 超时之上，避免慢模型（DeepSeek 等思考型模型常见）触发 fatal error
            // 留 30s 余量做响应解析与入库
            set_time_limit($effectiveTimeout + 30);

            $provider = getActiveProvider();

            // --- 构建请求体（基础字段 + 提供商特有参数） ---
            $requestBody = array_merge([
                'model'    => $provider['model'],
                'messages' => $messages,
                'stream'   => false,
            ], $provider['extra_params']);

            $jsonData = json_encode($requestBody, JSON_UNESCAPED_UNICODE);
            if ($jsonData === false) {
                return $this->makeError('请求体 JSON 编码失败');
            }

            // --- cURL 请求 ---
            $ch = curl_init($provider['base_url']);
            if ($ch === false) {
                return $this->makeError('cURL 初始化失败，请检查 PHP 是否启用 curl 扩展');
            }

            $sslVerify = AppConfig::bool('SSL_VERIFY', true);

            // 构建请求头：过滤空值避免被提供商拒绝
            $extraHdrs = [];
            foreach (($provider['extra_headers'] ?? []) as $hk => $hv) {
                if ((string)$hv !== '') {
                    $extraHdrs[] = $hk . ': ' . $hv;
                }
            }
            $httpHeaders = array_merge(
                ['Authorization: Bearer ' . $provider['api_key'], 'Content-Type: application/json'],
                $extraHdrs
            );

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $jsonData,
                CURLOPT_TIMEOUT        => $effectiveTimeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_HTTPHEADER     => $httpHeaders,
                CURLOPT_SSL_VERIFYPEER => $sslVerify,
                CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
            ]);

            $response  = curl_exec($ch);
            $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            $curlErrno = curl_errno($ch);

            // PHP 8.0+ 无需手动关闭
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }

            // --- 错误处理 ---

            // cURL 层面错误（网络不通、DNS 失败等）
            if ($curlError || $response === false) {
                $errorMsg = $curlError ?: ('cURL 执行失败 (errno=' . $curlErrno . ')');
                return $this->makeError('网络连接失败：' . $errorMsg);
            }

            // HTTP 状态码分类处理
            if ($httpCode === 401) {
                return $this->makeError('API 密钥无效或已过期，请检查 AI 提供商配置');
            }
            if ($httpCode === 429) {
                return $this->makeError('请求过于频繁，请稍后再试（API 限流）');
            }
            if ($httpCode === 400) {
                $detail = $response ? $this->safeSubstr($response, 0, 500) : '无响应';
                return $this->makeError('API 参数错误: ' . $detail);
            }
            if ($httpCode !== 200) {
                $detail = $response ? $this->safeSubstr($response, 0, 500) : '无响应';
                return $this->makeError('API 请求失败 (HTTP ' . $httpCode . ')：' . $detail);
            }

            // --- 响应解析 ---
            $responseData = json_decode($response, true);
            if ($responseData === null) {
                return $this->makeError('API 返回内容无法解析为 JSON');
            }

            // DeepSeek / OpenAI 兼容格式的 error 字段
            if (isset($responseData['error'])) {
                $providerMsg = $responseData['error']['message'] ?? json_encode($responseData['error']);
                return $this->makeError('AI API 错误: ' . $providerMsg);
            }

            // 提取 message content
            $content = $responseData['choices'][0]['message']['content'] ?? null;
            if ($content === null || $content === '') {
                if (!empty($responseData['choices'][0]['message']['reasoning'])) {
                    return $this->makeError('模型返回了推理内容（reasoning）但没有实际回复。请检查 AI 提供商配置中是否禁用了 thinking/reasoning 模式。');
                }
                return $this->makeError('API 响应格式异常，缺少 choices[0].message.content');
            }

            return $content;

        } catch (\Throwable $e) {
            return $this->makeError('请求过程发生异常：' . $e->getMessage());
        }
    }

    // ============================================================
    // 工具方法
    // ============================================================

    /**
     * 清洗 AI 可能包裹在 Markdown 代码块中的 JSON 内容
     *
     * @param string $text AI 原始返回
     * @return string 清洗后的纯净文本
     */
    public function cleanMarkdown(string $text): string {
        $text = trim($text);

        // 去除开头的 ```json / ```JavaScript 等
        $cleaned = preg_replace('/^```(?:json|javascript|JSON)?\s*/i', '', $text);
        // 去除结尾的 ```
        $cleaned = preg_replace('/\s*```\s*$/i', '', $cleaned);

        // 如果包含多个代码块，只提取第一个 JSON 对象
        $start = strpos($cleaned, '{');
        $end   = strrpos($cleaned, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $cleaned = substr($cleaned, $start, $end - $start + 1);
        }

        return trim($cleaned);
    }

    /**
     * 清洗 AI 返回的 JSON 数组（针对 `[...]` 形式）
     *
     * @param string $text AI 原始返回
     * @return string 清洗后的纯净 JSON 数组文本
     */
    private function cleanJsonArrayMarkdown(string $text): string {
        $text = trim($text);

        // 去除开头的 ```json / ```JavaScript 等
        $cleaned = preg_replace('/^```(?:json|javascript|JSON)?\s*/i', '', $text);
        // 去除结尾的 ```
        $cleaned = preg_replace('/\s*```\s*$/i', '', $cleaned);

        // 定位外层方括号
        $start = strpos($cleaned, '[');
        $end   = strrpos($cleaned, ']');
        if ($start !== false && $end !== false && $end > $start) {
            $cleaned = substr($cleaned, $start, $end - $start + 1);
        }

        return trim($cleaned);
    }

    /**
     * 判断返回值是否为错误数组
     *
     * @param mixed $value 待检测值
     * @return bool true=错误数组, false=正常数据
     */
    private function isError($value): bool {
        return is_array($value) && isset($value['status']) && $value['status'] === 'error';
    }

    /**
     * 构造标准错误响应
     *
     * @param string $message 人类可读的错误信息
     * @return array ['status'=>'error', 'message'=>'...']
     */
    private function makeError(string $message): array {
        return ['status' => 'error', 'message' => $message];
    }

    private function safeLower(string $text): string {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($text, 'UTF-8');
        }
        return strtolower($text);
    }

    private function safeSubstr(string $text, int $start, int $length): string {
        if (function_exists('mb_substr')) {
            return mb_substr($text, $start, $length, 'UTF-8');
        }
        return substr($text, $start, $length);
    }
}
