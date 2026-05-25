<?php
/**
 * @file qna.php
 * @brief 接口3：追问对话 - 处理带历史记忆的多轮对话，5轮上限拦截
 * @author Marx-Nexus Team
 * @version 3.0.0
 *
 * @method POST
 * @param JSON Body {"concept":"剩余价值","question":"那鸡腿算什么？"}
 * @return JSON 统一格式：{"success":true,"data":{"reply":"..."},"message":"ok","error":null,"meta":{}}
 *
 * @example POST /api/qna.php with body {"concept":"商品","question":"什么是二重性？"}
 */

// 加载 bootstrap（统一初始化入口）
require_once __DIR__ . '/bootstrap.php';

// 设置CORS响应头
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// 处理OPTIONS预检请求
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// 仅接受POST请求
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持POST请求', 405);
}

// 登录鉴权
require_once __DIR__ . '/classes/SessionManager.php';
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

// 加载业务依赖
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/LLMClient.php';
require_once __DIR__ . '/classes/PromptService.php';
require_once __DIR__ . '/classes/ChainSignature.php';
require_once __DIR__ . '/classes/UserConceptPathRepository.php';

try {
    // 1. 接收并解析POST JSON参数
    $rawInput = file_get_contents('php://input');
    $inputData = json_decode($rawInput, true);

    $conceptName   = isset($inputData['concept']) ? trim($inputData['concept']) : '';
    $questionText  = isset($inputData['question']) ? trim($inputData['question']) : '';
    $streamRequested = !empty($inputData['stream']);
    $reasoningEnabled = !empty($inputData['reasoning']);
    $streamStarted = false;

    if (empty($conceptName) || empty($questionText)) {
        Response::error('VALIDATION_FAILED', '概念名称和问题不能为空', 400);
        exit;
    }

    // 链路签名：从 body.chain（数组或逗号串）解析
    $chainArr       = ChainSignature::fromRequest($inputData['chain'] ?? '');
    $chainSignature = ChainSignature::compute($chainArr);

    $db = Database::getInstance();
    $currentUserId = (int) SessionManager::getUserId();
    $ucpRepo = new UserConceptPathRepository($db->getPDO());

    // 2. 强制每用户每日 AI 总调用上限（含全部 type 之和）
    require_once __DIR__ . '/classes/AuthService.php';
    AuthService::enforceDailyUserLimit($currentUserId);

    // 追问不再设单概念上限（由 ai.daily_user_limit 做每日兜底）。
    // 写入 qna_logs 时按 (user, keyword, chain_signature) 三联隔离
    $db->insertQNARecord($conceptName, 'user', $questionText, $currentUserId, $chainSignature);

    // 5. 记忆打包：合并多源上下文（仅当前链路）
    //    4a. 前端实时传来的对话历史
    $clientHistory = isset($inputData['history']) && is_array($inputData['history']) ? $inputData['history'] : [];
    //    4b. 数据库中持久化的历史对话（仅当前用户 + 当前链路）
    $dbHistory = $db->getQNAHistory($conceptName, $currentUserId, $chainSignature);
    //    4c. 深度解析内容（来自 user_concept_paths 的当前链路版本）
    $deepExplanation = null;
    $ucpRow = $ucpRepo->find($currentUserId, $conceptName, $chainSignature);
    if ($ucpRow && !empty($ucpRow['deep_explanation'])) {
        $deepExplanation = (string) $ucpRow['deep_explanation'];
    }

    // 构建最终上下文：system(深度解析) + clientHistory + dbHistory去重
    $mergedHistory = [];

    // 首先加入深度解析（如果存在）
    if ($deepExplanation) {
        $hasSystemMsg = false;
        foreach ($clientHistory as $msg) {
            if (isset($msg['role']) && $msg['role'] === 'system') {
                $hasSystemMsg = true;
                break;
            }
        }
        if (!$hasSystemMsg) {
            $mergedHistory[] = [
                'role' => 'system',
                'content' => PromptService::get('qna.deep_context', [
                    'concept' => $conceptName,
                    'deep_explanation' => $deepExplanation,
                ]),
            ];
        }
    }

    // 先放数据库历史：按 id ASC 时序返回，且当前问题已在 line 80 写入，
    // 末尾天然就是本次新问题，保证 messages 顺序正确。
    $existingKeys = [];
    foreach ($mergedHistory as $msg) {
        if (isset($msg['content'])) {
            $existingKeys[] = md5(($msg['role'] ?? '') . $msg['content']);
        }
    }
    foreach ($dbHistory as $record) {
        $key = md5(($record['role'] ?? '') . ($record['content'] ?? ''));
        if (!in_array($key, $existingKeys)) {
            $mergedHistory[] = [
                'role'    => $record['role'],
                'content' => $record['content']
            ];
            $existingKeys[] = $key;
        }
    }
    // 再去重追加客户端历史（兜底未持久化的消息，正常应已全部命中 db）
    foreach ($clientHistory as $msg) {
        if (!isset($msg['content']) || !isset($msg['role'])) continue;
        $key = md5($msg['role'] . $msg['content']);
        if (!in_array($key, $existingKeys)) {
            $mergedHistory[] = $msg;
            $existingKeys[] = $key;
        }
    }

    // 6. 记录 AI 调用账本
    require_once __DIR__ . '/classes/AILedgerService.php';
    $ledger = new AILedgerService(Database::getInstance()->getPDO());
    $ledger->record('qna', $currentUserId);

    // 7. 调用AI生成回复（携带完整合并后的上下文）
    AppLogger::info('QNA_REQUEST_START', ['concept' => $conceptName, 'stream' => $streamRequested]);

    $llmClient = LLMClient::getInstance();

    if ($streamRequested) {
        // 流式分支：SSE 输出 delta，最终 done 事件携带完整 reply
        if (function_exists('session_write_close')) {
            session_write_close();
        }

        qnaStartStream();
        $streamStarted = true;
        qnaSendStreamEvent('start', ['concept' => $conceptName, 'reasoning' => $reasoningEnabled]);

        $streamOptions = [
            'reasoning_enabled' => $reasoningEnabled,
            'on_thinking' => function (string $delta): void {
                qnaSendStreamEvent('thinking', ['text' => $delta]);
            },
        ];

        $result = $llmClient->streamQNAReply($conceptName, $mergedHistory, function (string $delta): void {
            qnaSendStreamEvent('delta', ['text' => $delta]);
        }, $streamOptions);

        if (!is_array($result) || !isset($result['status'])) {
            qnaSendStreamEvent('error', ['message' => '大模型返回格式异常']);
            exit;
        }

        if ($result['status'] === 'error') {
            AppLogger::warning('QNA_AI_FAILED', ['concept' => $conceptName, 'reason' => $result['message']]);
            qnaSendStreamEvent('error', ['code' => 'LLM_REQUEST_FAILED', 'message' => $result['message'] ?? '大模型调用失败']);
            exit;
        }

        $aiReply = (string)$result['data'];
        $aiReasoning = isset($result['reasoning']) ? (string)$result['reasoning'] : '';
        $db->insertQNARecord($conceptName, 'assistant', $aiReply, $currentUserId, $chainSignature, $aiReasoning);

        AppLogger::info('QNA_REQUEST_SUCCESS', ['concept' => $conceptName, 'stream' => true]);

        qnaSendStreamEvent('done', [
            'reply' => $aiReply,
            'reasoning' => $aiReasoning,
        ]);
        exit;
    }

    // 非流式：原行为保留
    $result = $llmClient->generateQNAReply($conceptName, $mergedHistory);

    // 7. 检查LLM调用是否成功
    if (!is_array($result) || !isset($result['status'])) {
        throw new RuntimeException('大模型返回格式异常');
    }

    if ($result['status'] === 'error') {
        AppLogger::warning('QNA_AI_FAILED', ['concept' => $conceptName, 'reason' => $result['message']]);
        Response::error('LLM_REQUEST_FAILED', $result['message'] ?? '大模型调用失败');
        exit;
    }

    // 8. 获取AI回复并记录到日志
    $aiReply = $result['data'];
    $db->insertQNARecord($conceptName, 'assistant', $aiReply, $currentUserId, $chainSignature);

    AppLogger::info('QNA_REQUEST_SUCCESS', ['concept' => $conceptName]);

    // 9. 返回AI回复给前端
    Response::success([
        'reply' => $aiReply,
    ], '追问回复成功');

} catch (Throwable $exception) {
    AppLogger::error('QNA_REQUEST_FAILED', ['message' => $exception->getMessage(), 'trace' => $exception->getTraceAsString()]);
    if (!empty($streamRequested) && !empty($streamStarted)) {
        qnaSendStreamEvent('error', ['code' => 'SERVER_ERROR', 'message' => '追问对话失败，请稍后重试']);
        exit;
    }
    Response::error('SERVER_ERROR', '追问对话失败，请稍后重试', 500, AppConfig::isDebug() ? $exception->getMessage() : null);
}

function qnaStartStream(): void {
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

function qnaSendStreamEvent(string $event, array $data): void {
    if (function_exists('connection_aborted') && connection_aborted()) {
        return;
    }
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n\n";
    @ob_flush();
    @flush();
}
