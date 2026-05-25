<?php

class ChatToolOrchestrator {
    private ChatToolRegistry $registry;
    private ChatAgentRunRepository $agentRunRepo;
    private ChatToolRunRepository $toolRunRepo;
    private ChatMessageRepository $messageRepo;
    private array $executors;

    public function __construct(ChatToolRegistry $registry, ChatAgentRunRepository $agentRunRepo, ChatToolRunRepository $toolRunRepo, ChatMessageRepository $messageRepo, array $executors = []) {
        $this->registry = $registry;
        $this->agentRunRepo = $agentRunRepo;
        $this->toolRunRepo = $toolRunRepo;
        $this->messageRepo = $messageRepo;
        $this->executors = $executors;
    }

    public function runBeforeModel(array $input): array {
        $settings = is_array($input['settings'] ?? null) ? $input['settings'] : [];
        if (empty($settings['chat.tools_enabled'])) {
            return $this->emptyResult();
        }
        $content = trim((string)($input['content'] ?? ''));
        $toolCalls = $this->planToolCalls($content, $settings, $input);
        if (empty($toolCalls)) {
            $toolCalls = $this->detectToolCalls($content);
        }
        // 每次对话自动注入时间工具，让 AI 始终感知当前时间
        $hasTimeCall = false;
        foreach ($toolCalls as $call) {
            if (($call['name'] ?? '') === 'get_current_time') {
                $hasTimeCall = true;
                break;
            }
        }
        if (!$hasTimeCall) {
            array_unshift($toolCalls, [
                'name' => 'get_current_time',
                'arguments' => ['timezone' => 'Asia/Shanghai'],
            ]);
        }
        if (empty($toolCalls)) {
            return $this->emptyResult();
        }
        $conversationId = (int)($input['conversation_id'] ?? 0);
        $userId = (int)($input['user_id'] ?? 0);
        $assistantMessageId = (int)($input['assistant_message_id'] ?? 0);
        $generationRunId = (string)($input['generation_run_id'] ?? '');
        if ($conversationId <= 0 || $userId <= 0 || $assistantMessageId <= 0) {
            return $this->emptyResult();
        }
        $maxRounds = max(1, min(5, max((int)($settings['chat.tools_max_rounds'] ?? 1), (int)($settings['chat.tool_planner_max_calls'] ?? 3))));
        $agentRun = $this->agentRunRepo->create($conversationId, $userId, $assistantMessageId, $generationRunId, 'auto', $maxRounds);
        $steps = [];
        $contextLines = [];
        $failureLines = [];
        $completedResults = [];
        $rounds = 0;
        foreach ($toolCalls as $call) {
            if ($rounds >= $maxRounds) {
                break;
            }
            $rounds++;
            $toolName = (string)($call['name'] ?? '');
            $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
            $arguments = $this->resolveChainedArguments($toolName, $arguments, $completedResults);
            $tool = $this->registry->findEnabled($toolName);
            if ($tool === null) {
                $steps[] = $this->step($toolName, 'failed', '工具不可用', '', []);
                $failureLines[] = '- ' . $toolName . '：工具不可用';
                continue;
            }
            $executorType = (string)($tool['executor_type'] ?? 'local');
            $startedAt = microtime(true);
            $toolRun = $this->toolRunRepo->start((string)$agentRun['run_id'], $conversationId, $assistantMessageId, $userId, $toolName, $executorType, $arguments);
            $this->agentRunRepo->incrementToolRound((string)$agentRun['run_id'], $userId);
            try {
                $executor = $this->executors[$executorType] ?? null;
                if (!$executor instanceof ChatToolExecutorInterface) {
                    throw new RuntimeException('工具执行器不可用');
                }
                $result = $executor->execute($tool, $arguments, [
                    'conversation_id' => $conversationId,
                    'assistant_message_id' => $assistantMessageId,
                    'user_id' => $userId,
                    'agent_run_id' => (string)$agentRun['run_id'],
                    'tool_run_id' => (int)($toolRun['id'] ?? 0),
                    'settings' => $settings,
                ]);
                $durationMs = (int)round((microtime(true) - $startedAt) * 1000);
                if (($result['status'] ?? '') === 'completed') {
                    $savedRun = $this->toolRunRepo->complete((int)$toolRun['id'], $userId, $result, $durationMs);
                    $summary = $this->resultSummary($result);
                    $completedResults[$toolName] = $result;
                    $steps[] = $this->step($toolName, 'completed', (string)($tool['title'] ?? $toolName), $summary, $savedRun ?: []);
                    if ($summary !== '') {
                        $contextLines[] = '- ' . (string)($tool['title'] ?? $toolName) . '：' . $summary;
                    }
                } else {
                    $error = (string)($result['error'] ?? '工具执行失败');
                    $savedRun = $this->toolRunRepo->fail((int)$toolRun['id'], $userId, (string)($result['error_code'] ?? 'TOOL_FAILED'), $error, $durationMs);
                    $steps[] = $this->step($toolName, 'failed', (string)($tool['title'] ?? $toolName), $error, $savedRun ?: []);
                    $failureLines[] = '- ' . (string)($tool['title'] ?? $toolName) . '：' . $error;
                }
            } catch (Throwable $e) {
                $durationMs = (int)round((microtime(true) - $startedAt) * 1000);
                $savedRun = $this->toolRunRepo->fail((int)$toolRun['id'], $userId, 'TOOL_EXCEPTION', $e->getMessage(), $durationMs);
                $steps[] = $this->step($toolName, 'failed', (string)($tool['title'] ?? $toolName), $e->getMessage(), $savedRun ?: []);
                $failureLines[] = '- ' . (string)($tool['title'] ?? $toolName) . '：' . $e->getMessage();
            }
        }
        $status = $this->hasFailedStep($steps) ? 'failed' : 'completed';
        $this->agentRunRepo->markStatus((string)$agentRun['run_id'], $userId, $status);
        $this->saveStepsToMessage($assistantMessageId, $userId, $steps, $agentRun);
        return [
            'agent_run' => $agentRun,
            'steps' => $steps,
            'context_message' => $this->buildContextMessage($contextLines, $failureLines),
        ];
    }

    private function planToolCalls(string $content, array $settings, array $input): array {
        if ($content === '') {
            return [];
        }
        if (isset($input['planned_tool_calls']) && is_array($input['planned_tool_calls'])) {
            return $this->sanitizeToolCalls($input['planned_tool_calls'], (int)($settings['chat.tool_planner_max_calls'] ?? 3));
        }
        if (!empty($input['skip_llm_planner'])) {
            return [];
        }
        if (empty($settings['chat.tool_planner_enabled']) || !AppConfig::bool('CHAT_TOOL_PLANNER_ENABLED', true)) {
            return [];
        }
        $provider = is_array($input['planner_provider'] ?? null) ? $input['planner_provider'] : [];
        if (empty($provider) || trim((string)($provider['api_key'] ?? '')) === '' || trim((string)($provider['base_url'] ?? '')) === '' || trim((string)($provider['model'] ?? '')) === '') {
            return [];
        }
        $tools = $this->plannerToolDefinitions();
        if (empty($tools)) {
            return [];
        }
        try {
            $client = new ChatAIClient($provider);
            $result = $client->completeMessages([
                [
                    'role' => 'system',
                    'content' => $this->plannerSystemPrompt($tools, (int)($settings['chat.tool_planner_max_calls'] ?? 3)),
                ],
                [
                    'role' => 'user',
                    'content' => $content,
                ],
            ], [
                'temperature' => 0,
                'max_tokens' => 500,
                'timeout_seconds' => 20,
                'disable_reasoning' => true,
            ]);
            if (!is_array($result) || ($result['status'] ?? '') !== 'success') {
                return [];
            }
            return $this->parsePlannerResponse((string)($result['data'] ?? ''), (int)($settings['chat.tool_planner_max_calls'] ?? 3));
        } catch (Throwable $e) {
            return [];
        }
    }

    private function detectToolCalls(string $content): array {
        if ($content === '') {
            return [];
        }
        $url = $this->extractFirstUrl($content);
        if ($url !== '' && !preg_match('/(不要|别|不用|无需).{0,8}(打开|读取|访问|联网|工具)/iu', $content) && preg_match('/(读取|打开|访问|看看|看下|看一下|总结|概括|摘要|分析|解析|提取|网页|链接|网址|url|这[个条篇]?|内容|讲了什么|说了什么|什么意思)/iu', $content)) {
            return [[
                'name' => 'fetch_url',
                'arguments' => ['url' => $url, 'max_chars' => 6000],
            ]];
        }
        if (preg_match('/(联网|网络搜索|上网|网上|搜索|搜一下|搜搜|搜个|查一下|查一查|查查|帮我查|检索|找一下|找找|最新|最近|新闻|资讯|资料|实时|现在的|当前的|有没有).{0,120}/iu', $content)) {
            $calls = [];
            if (preg_match('/(今天|今日|当天|最新|最近|刚刚|现在|当前|实时|today|now)/iu', $content)) {
                $calls[] = [
                    'name' => 'get_current_time',
                    'arguments' => ['timezone' => 'Asia/Shanghai'],
                ];
            }
            $calls[] = [
                'name' => 'web_search',
                'arguments' => ['query' => $this->cleanSearchQuery($content), 'count' => 5],
            ];
            return $calls;
        }
        if (preg_match('/((现在|当前|今天|今日|此刻|北京时间|本地时间).{0,16}(几点|时间|日期|星期|周几|礼拜几|几号|几月几号)|几点了|今天几号|今天星期几|今天周几|现在时间|当前时间|当前日期|今天日期)/iu', $content)) {
            return [[
                'name' => 'get_current_time',
                'arguments' => ['timezone' => 'Asia/Shanghai'],
            ]];
        }
        // 相对时间词：当用户提到相对日期/时间，获取当前时间帮助 AI 理解上下文
        // 例如"昨天发生了什么"→ AI 需要知道"昨天"是哪天才能准确回答
        if (preg_match('/(昨天|前天|明天|后天|刚刚|刚才|这会儿?|上周|下周|这周|本周|上个月|下个月|本月|今年|去年|明年|大前天|大后天)/iu', $content)
            && !preg_match('/(不要|别|不用|无需).{0,8}(时间|工具|调用|联网)/iu', $content)) {
            return [[
                'name' => 'get_current_time',
                'arguments' => ['timezone' => 'Asia/Shanghai'],
            ]];
        }
        return [];
    }

    private function plannerToolDefinitions(): array {
        $tools = [];
        foreach ($this->registry->listEnabled() as $tool) {
            if (($tool['result_type'] ?? '') === 'file') {
                continue;
            }
            $tools[] = [
                'name' => (string)($tool['name'] ?? ''),
                'description' => (string)($tool['description'] ?? ''),
                'parameters_schema' => is_array($tool['parameters_schema'] ?? null) ? $tool['parameters_schema'] : [],
            ];
        }
        return array_values(array_filter($tools, function (array $tool): bool {
            return $tool['name'] !== '';
        }));
    }

    private function plannerSystemPrompt(array $tools, int $maxCalls): string {
        $maxCalls = max(1, min(5, $maxCalls));
        return "你是聊天系统的工具规划器。你只决定是否需要调用工具，不回答用户问题。\n"
            . "必须只输出 JSON，不要输出 Markdown、解释或代码块。\n"
            . "输出格式：{\"tool_calls\":[{\"name\":\"工具名\",\"arguments\":{}}]}\n"
            . "如果不需要工具，输出：{\"tool_calls\":[]}\n"
            . "最多 {$maxCalls} 个工具调用。只能使用下列工具。\n"
            . "如果用户问题依赖今天、当前日期、当前时间、最新消息，通常先调用 get_current_time。\n"
            . "如果需要联网资料或新闻，再调用 web_search。\n"
            . "如果用户给出 URL 并要求读取、总结或分析网页，调用 fetch_url。\n"
            . "可用工具 JSON：\n"
            . json_encode($tools, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function parsePlannerResponse(string $text, int $maxCalls): array {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $text = preg_replace('/^```(?:json)?\s*/i', '', $text) ?? $text;
        $text = preg_replace('/\s*```$/', '', $text) ?? $text;
        $decoded = json_decode($text, true);
        if (!is_array($decoded)) {
            $json = $this->extractJsonObject($text);
            $decoded = $json !== '' ? json_decode($json, true) : null;
        }
        if (!is_array($decoded)) {
            return [];
        }
        $calls = $decoded['tool_calls'] ?? $decoded['tools'] ?? [];
        return is_array($calls) ? $this->sanitizeToolCalls($calls, $maxCalls) : [];
    }

    private function extractJsonObject(string $text): string {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return '';
        }
        return substr($text, $start, $end - $start + 1);
    }

    private function sanitizeToolCalls(array $calls, int $maxCalls): array {
        $allowed = [];
        foreach ($this->registry->listEnabled() as $tool) {
            $allowed[(string)($tool['name'] ?? '')] = true;
        }
        $sanitized = [];
        foreach ($calls as $call) {
            if (!is_array($call)) {
                continue;
            }
            $name = trim((string)($call['name'] ?? $call['tool_name'] ?? ''));
            if ($name === '' || empty($allowed[$name])) {
                continue;
            }
            $arguments = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
            $sanitized[] = [
                'name' => $name,
                'arguments' => $arguments,
            ];
            if (count($sanitized) >= max(1, min(5, $maxCalls))) {
                break;
            }
        }
        return $sanitized;
    }

    private function resolveChainedArguments(string $toolName, array $arguments, array $completedResults): array {
        if ($toolName !== 'web_search') {
            return $arguments;
        }
        $query = trim((string)($arguments['query'] ?? ''));
        if ($query === '') {
            return $arguments;
        }
        $timeResult = is_array($completedResults['get_current_time'] ?? null) ? $completedResults['get_current_time'] : [];
        $date = (string)($timeResult['data']['date'] ?? '');
        if ($date !== '' && preg_match('/(今天|今日|当天|最新|现在|当前|today)/iu', $query) && strpos($query, $date) === false) {
            $arguments['query'] = $date . ' ' . $query;
        }
        return $arguments;
    }

    private function extractFirstUrl(string $content): string {
        if (preg_match('#https?://[^\s<>"\']+#iu', $content, $match)) {
            return rtrim($match[0], "。；;，,)");
        }
        return '';
    }

    private function cleanSearchQuery(string $content): string {
        $query = preg_replace('/\s+/u', ' ', trim($content)) ?? trim($content);
        $query = preg_replace('/^(请|帮我|麻烦|能不能|可以)?(联网|网络搜索|上网|网上|搜索|搜一下|搜搜|查一下|查一查|查查|帮我查|检索|找一下|找找|网上查一下)\s*/u', '', $query) ?? $query;
        if (function_exists('mb_strlen') && function_exists('mb_substr') && mb_strlen($query, 'UTF-8') > 120) {
            return mb_substr($query, 0, 120, 'UTF-8');
        }
        if (!function_exists('mb_strlen') && strlen($query) > 240) {
            return substr($query, 0, 240);
        }
        return $query;
    }

    private function saveStepsToMessage(int $assistantMessageId, int $userId, array $steps, array $agentRun): void {
        $message = $this->messageRepo->find($assistantMessageId, $userId);
        if ($message === null) {
            return;
        }
        $metadata = is_array($message['metadata'] ?? null) ? $message['metadata'] : [];
        $metadata['tool_steps'] = $steps;
        $metadata['agent_run'] = [
            'run_id' => (string)($agentRun['run_id'] ?? ''),
            'status' => 'completed',
        ];
        $this->messageRepo->updateMetadata($assistantMessageId, $userId, $metadata);
    }

    private function resultSummary(array $result): string {
        $content = trim((string)($result['content'] ?? ''));
        if ($content !== '') {
            return $content;
        }
        if (isset($result['data']) && is_array($result['data'])) {
            return json_encode($result['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }
        return '';
    }

    private function buildContextMessage(array $contextLines, array $failureLines): string {
        $parts = [];
        if (!empty($contextLines)) {
            $parts[] = "以下是本轮已调用工具得到的结果，请基于这些结果回答用户，不要编造工具没有提供的信息：\n" . implode("\n", $contextLines);
        }
        if (!empty($failureLines)) {
            $parts[] = "以下工具本轮调用失败。请不要声称已经获得实时结果，也不要要求用户打开不存在的前端联网开关；请基于失败原因说明无法完成实时查询，并给出可重试或检查配置的建议：\n" . implode("\n", $failureLines);
        }
        return implode("\n\n", $parts);
    }

    private function step(string $toolName, string $status, string $title, string $summary, array $toolRun): array {
        return [
            'tool_name' => $toolName,
            'title' => $title !== '' ? $title : $toolName,
            'status' => $status,
            'summary' => $summary,
            'tool_run_id' => (int)($toolRun['id'] ?? 0),
            'duration_ms' => (int)($toolRun['duration_ms'] ?? 0),
        ];
    }

    private function hasFailedStep(array $steps): bool {
        foreach ($steps as $step) {
            if (($step['status'] ?? '') === 'failed') {
                return true;
            }
        }
        return false;
    }

    private function emptyResult(): array {
        return [
            'agent_run' => null,
            'steps' => [],
            'context_message' => '',
        ];
    }
}
