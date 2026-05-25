<?php

require_once __DIR__ . '/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Client-Id');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/classes/SessionManager.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/LLMClient.php';
require_once __DIR__ . '/classes/LearningConceptRepository.php';
require_once __DIR__ . '/classes/AILedgerService.php';

SessionManager::start();
$userId = SessionManager::getUserId();
if (!$userId) {
    Response::error('AUTH_REQUIRED', '请先登录', 401);
}

$pdo = Database::getInstance()->getPDO();
$repo = new LearningConceptRepository($pdo);
$llm = LLMClient::getInstance();
$streamRequested = false;
$streamStarted = false;

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $action = trim($_GET['action'] ?? 'detail');
        $pathId = (int)($_GET['path_id'] ?? 0);
        $itemId = (int)($_GET['item_id'] ?? 0);
        if ($pathId <= 0 || $itemId <= 0) {
            Response::error('VALIDATION_FAILED', '缺少学习路径或步骤参数', 400);
        }

        $context = $repo->getContext($pathId, $itemId, (int)$userId);
        if (!$context) {
            Response::error('NOT_FOUND', '学习路径步骤不存在或无权限访问', 404);
        }

        if ($action === 'qna-history') {
            $concept = $repo->findByItem($pathId, $itemId, (int)$userId);
            $history = $concept ? $repo->getQnaHistory((int)$concept['id'], (int)$userId) : [];
            Response::success(['history' => $history], '获取成功');
        }

        $concept = getOrCreateLearningConcept($repo, $llm, (int)$userId, $context);
        Response::success($repo->toResponse($concept, $context), '获取成功');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data)) {
            Response::error('VALIDATION_FAILED', '请求体必须是 JSON', 400);
        }

        $action = trim($data['action'] ?? '');
        $streamRequested = !empty($data['stream']);
        $pathId = (int)($data['path_id'] ?? 0);
        $itemId = (int)($data['item_id'] ?? 0);
        if ($pathId <= 0 || $itemId <= 0) {
            Response::error('VALIDATION_FAILED', '缺少学习路径或步骤参数', 400);
        }

        $context = $repo->getContext($pathId, $itemId, (int)$userId);
        if (!$context) {
            Response::error('NOT_FOUND', '学习路径步骤不存在或无权限访问', 404);
        }

        if ($action === 'deep_parse') {
            $concept = getOrCreateLearningConcept($repo, $llm, (int)$userId, $context);
            if (!empty($concept['deep_explanation'])) {
                if ($streamRequested) {
                    if (function_exists('session_write_close')) {
                        session_write_close();
                    }
                    learningConceptStartStream();
                    $streamStarted = true;
                    learningConceptSendStreamEvent('start', ['keyword' => $context['item']['keyword'], 'cached' => true]);
                    learningConceptSendStreamEvent('delta', ['text' => $concept['deep_explanation']]);
                    learningConceptSendStreamEvent('done', [
                        'deep_explanation' => $concept['deep_explanation'],
                        'cached'           => true
                    ]);
                    exit;
                }

                Response::success(['deep_explanation' => $concept['deep_explanation']], '获取成功');
            }

            recordLearningConceptCall((int)$userId);
            if ($streamRequested) {
                if (function_exists('session_write_close')) {
                    session_write_close();
                }
                learningConceptStartStream();
                $streamStarted = true;
                learningConceptSendStreamEvent('start', ['keyword' => $context['item']['keyword'], 'cached' => false]);

                $result = $llm->streamLearningConceptDeep(buildLearningConceptVariables($context, $concept), function (string $delta): void {
                    learningConceptSendStreamEvent('delta', ['text' => $delta]);
                });
                if ($result['status'] === 'error') {
                    learningConceptSendStreamEvent('error', ['code' => 'LLM_REQUEST_FAILED', 'message' => $result['message'] ?? '大模型调用失败']);
                    exit;
                }

                $repo->saveDeepExplanation((int)$concept['id'], $result['data']);
                learningConceptSendStreamEvent('done', [
                    'deep_explanation' => $result['data'],
                    'cached'           => false
                ]);
                exit;
            }

            $result = $llm->generateLearningConceptDeep(buildLearningConceptVariables($context, $concept));
            if ($result['status'] === 'error') {
                Response::error('LLM_REQUEST_FAILED', $result['message'], 400);
            }

            $repo->saveDeepExplanation((int)$concept['id'], $result['data']);
            Response::success(['deep_explanation' => $result['data']], '深度解析成功');
        }

        if ($action === 'qna') {
            $question = trim($data['question'] ?? '');
            if ($question === '') {
                Response::error('VALIDATION_FAILED', '问题不能为空', 400);
            }

            $concept = getOrCreateLearningConcept($repo, $llm, (int)$userId, $context);
            $repo->addQnaLog((int)$concept['id'], (int)$userId, $pathId, $itemId, 'user', $question);

            $history = is_array($data['history'] ?? null) ? $data['history'] : [];
            $dbHistory = $repo->getQnaHistory((int)$concept['id'], (int)$userId);
            $messages = mergeLearningQnaHistory($history, $dbHistory);

            $variables = buildLearningConceptVariables($context, $concept);

            // 流式分支：SSE 输出 delta，最终 done 事件携带完整 reply
            if ($streamRequested) {
                if (function_exists('session_write_close')) {
                    session_write_close();
                }
                $reasoningEnabled = !empty($data['reasoning']);
                recordLearningConceptCall((int)$userId);
                learningConceptStartStream();
                $streamStarted = true;
                learningConceptSendStreamEvent('start', ['keyword' => $context['item']['keyword'], 'reasoning' => $reasoningEnabled]);

                $streamOptions = [
                    'reasoning_enabled' => $reasoningEnabled,
                    'on_thinking' => function (string $delta): void {
                        learningConceptSendStreamEvent('thinking', ['text' => $delta]);
                    },
                ];

                $result = $llm->streamLearningConceptQNA($variables, $messages, function (string $delta): void {
                    learningConceptSendStreamEvent('delta', ['text' => $delta]);
                }, $streamOptions);

                if (!is_array($result) || !isset($result['status'])) {
                    learningConceptSendStreamEvent('error', ['message' => '大模型返回格式异常']);
                    exit;
                }

                if ($result['status'] === 'error') {
                    learningConceptSendStreamEvent('error', ['code' => 'LLM_REQUEST_FAILED', 'message' => $result['message'] ?? '大模型调用失败']);
                    exit;
                }

                $aiReply = (string)$result['data'];
                $aiReasoning = isset($result['reasoning']) ? (string)$result['reasoning'] : '';
                $repo->addQnaLog((int)$concept['id'], (int)$userId, $pathId, $itemId, 'assistant', $aiReply, $aiReasoning);

                learningConceptSendStreamEvent('done', [
                    'reply' => $aiReply,
                    'reasoning' => $aiReasoning,
                ]);
                exit;
            }

            // 非流式：保留原行为
            recordLearningConceptCall((int)$userId);
            $result = $llm->generateLearningConceptQNA($variables, $messages);
            if ($result['status'] === 'error') {
                Response::error('LLM_REQUEST_FAILED', $result['message'], 400);
            }

            $repo->addQnaLog((int)$concept['id'], (int)$userId, $pathId, $itemId, 'assistant', $result['data']);
            Response::success(['reply' => $result['data']], '追问回复成功');
        }

        Response::error('VALIDATION_FAILED', '未知操作', 400);
    }

    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET / POST', 405);
} catch (Throwable $e) {
    AppLogger::error('LEARNING_CONCEPT_ERROR', ['message' => $e->getMessage()]);
    if ($streamRequested && $streamStarted) {
        learningConceptSendStreamEvent('error', ['code' => 'SERVER_ERROR', 'message' => '学习概念服务异常，请稍后重试']);
        exit;
    }
    Response::error('SERVER_ERROR', '学习概念服务异常，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

function getOrCreateLearningConcept(LearningConceptRepository $repo, LLMClient $llm, int $userId, array $context): array {
    $concept = $repo->findByItem((int)$context['path']['id'], (int)$context['item']['id'], $userId);
    if ($concept) {
        return $concept;
    }

    recordLearningConceptCall($userId);
    $result = $llm->generateLearningConceptJSON(buildLearningConceptVariables($context));
    if ($result['status'] === 'error') {
        Response::error('LLM_REQUEST_FAILED', $result['message'], 400);
    }

    return $repo->saveBase($userId, $context, trim($result['data']['base_explanation']));
}

function buildLearningConceptVariables(array $context, ?array $concept = null): array {
    $pathItems = [];
    foreach ($context['items'] as $item) {
        $pathItems[] = $item['order_index'] . '. ' . $item['keyword'] . '：' . $item['reason'];
    }

    return [
        'keyword' => $context['item']['keyword'],
        'path_title' => $context['path']['title'],
        'path_goal' => $context['path']['goal'],
        'order_index' => (string)$context['item']['order_index'],
        'item_reason' => $context['item']['reason'],
        'path_items' => implode("\n", $pathItems),
        'previous_keyword' => $context['previous']['keyword'] ?? '无',
        'next_keyword' => $context['next']['keyword'] ?? '无',
        'base_explanation' => $concept['base_explanation'] ?? '',
        'deep_explanation' => $concept['deep_explanation'] ?? '',
    ];
}

function mergeLearningQnaHistory(array $clientHistory, array $dbHistory): array {
    // dbHistory 按 id ASC 返回，且当前问题已通过 addQnaLog 写入，末尾必为本次新问题。
    // 先合 dbHistory 保证时序正确，再去重追加 clientHistory 兜底未持久化的消息。
    $messages = [];
    $seen = [];
    foreach (array_merge($dbHistory, $clientHistory) as $msg) {
        $role = ($msg['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
        $content = trim((string)($msg['content'] ?? ''));
        if ($content === '') {
            continue;
        }
        $key = md5($role . $content);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $messages[] = ['role' => $role, 'content' => $content];
    }
    return $messages;
}

function recordLearningConceptCall(int $userId): void {
    // 强制每用户每日 AI 总调用上限（含全部 type 之和）。
    // 放在 ledger->record 之前：超限时直接 Response::error 终止，不记错账。
    require_once __DIR__ . '/classes/AuthService.php';
    AuthService::enforceDailyUserLimit($userId);

    $ledger = new AILedgerService(Database::getInstance()->getPDO());
    $ledger->record('learning_path', $userId);
}

function learningConceptStartStream(): void {
    // 客户端断开后继续执行，保证生成完成后能写库（"后台跑完入库"语义）
    @ignore_user_abort(true);
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    @ini_set('zlib.output_compression', '0');
    @ini_set('output_buffering', 'off');
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache, no-transform');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) {
        if (!@ob_end_flush()) {
            break;
        }
    }
    @ob_implicit_flush(true);
}

function learningConceptSendStreamEvent(string $event, array $data): void {
    // 客户端已断开时直接跳过输出，但脚本会继续运行至 LLM 完整生成 + 入库
    if (function_exists('connection_aborted') && connection_aborted()) {
        return;
    }
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n\n";
    @ob_flush();
    @flush();
}
