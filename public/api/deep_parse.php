<?php
/**
 * @file deep_parse.php
 * @brief 接口2：深度解析 - 按 (user_id, keyword, chain_signature) 缓存
 * @version 4.0.0
 *
 * 关键变更（v4.0.0）：
 *   - 缓存键改为 (user_id, keyword, chain_signature)，从 user_concept_paths.deep_explanation 读写。
 *   - 必须先调过 explore（即用户已有这条 user_concept_paths 记录）后才能深度解析；否则返回 404。
 *   - concept_nodes.deep_explanation 不再被新生成路径写入。
 *
 * @method GET
 * @param string $_GET['concept']  概念名称
 * @param string $_GET['chain']    可选，前序节点链路（逗号分隔）
 * @param string $_GET['stream']   可选，"1" 时走 SSE
 */

require_once __DIR__ . '/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Client-Id');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/classes/SessionManager.php';
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/LLMClient.php';
require_once __DIR__ . '/classes/AuthService.php';
require_once __DIR__ . '/classes/AILedgerService.php';
require_once __DIR__ . '/classes/ChainSignature.php';
require_once __DIR__ . '/classes/UserConceptPathRepository.php';

$streamRequested = false;
$streamStarted   = false;

try {
    $conceptName = isset($_GET['concept']) ? trim($_GET['concept']) : '';
    if ($conceptName === '') {
        Response::error('VALIDATION_FAILED', '概念名称不能为空', 400);
    }
    $rawChain        = $_GET['chain'] ?? '';
    $chainArr        = ChainSignature::fromRequest($rawChain);
    $chainSignature  = ChainSignature::compute($chainArr);
    $chainCsv        = implode(',', $chainArr);
    $streamRequested = isset($_GET['stream']) && $_GET['stream'] === '1';
    $reasoningEnabled = isset($_GET['reasoning']) && ($_GET['reasoning'] === '1' || $_GET['reasoning'] === 'true');

    $userId = (int) SessionManager::getUserId();

    $db   = Database::getInstance();
    $pdo  = $db->getPDO();
    $repo = new UserConceptPathRepository($pdo);

    // 1. 必须先调过 explore：找到对应 (user, keyword, sig) 行
    $row = $repo->find($userId, $conceptName, $chainSignature);
    if ($row === null) {
        Response::error('CONCEPT_NOT_FOUND', '该链路下尚未探索此概念，请先调用 explore 接口', 404);
    }

    // 2. 缓存命中：直接返回 deep_explanation
    if (!empty($row['deep_explanation'])) {
        $cached = (string) $row['deep_explanation'];
        $repo->touchVisited((int) $row['id']);

        if ($streamRequested) {
            deepParseStartStream();
            $streamStarted = true;
            deepParseSendStreamEvent('start', ['keyword' => $conceptName, 'cached' => true]);
            deepParseSendStreamEvent('delta', ['text' => $cached]);
            deepParseSendStreamEvent('done', [
                'keyword'          => $conceptName,
                'deep_explanation' => $cached,
                'cached'           => true,
            ]);
            exit;
        }

        Response::success([
            'keyword'          => $conceptName,
            'deep_explanation' => $cached,
            'cached'           => true,
        ], '从缓存加载');
    }

    // 3. AI 实时生成开关
    if (!AuthService::isRealtimeGenerationEnabled()) {
        Response::error('AI_GENERATION_DISABLED', 'AI 实时生成功能已被管理员关闭');
    }

    // 4. 每用户每日 AI 总调用上限
    AuthService::enforceDailyUserLimit($userId);

    AppLogger::info('AI_DEEP_PARSE_START', [
        'concept'         => $conceptName,
        'chain_signature' => $chainSignature,
    ]);

    $llmClient = LLMClient::getInstance();

    if ($streamRequested) {
        if (function_exists('session_write_close')) {
            session_write_close();
        }

        deepParseStartStream();
        $streamStarted = true;
        deepParseSendStreamEvent('start', [
            'keyword' => $conceptName,
            'cached' => false,
            'reasoning' => $reasoningEnabled,
        ]);

        $streamOptions = [
            'reasoning_enabled' => $reasoningEnabled,
            'on_thinking' => function (string $delta): void {
                deepParseSendStreamEvent('thinking', ['text' => $delta]);
            },
        ];

        $result = $llmClient->streamDeepExplanation($conceptName, $chainCsv, function (string $delta): void {
            deepParseSendStreamEvent('delta', ['text' => $delta]);
        }, $streamOptions);

        if (!is_array($result) || !isset($result['status'])) {
            deepParseSendStreamEvent('error', ['message' => '大模型返回格式异常']);
            exit;
        }

        if ($result['status'] === 'error') {
            AppLogger::warning('AI_DEEP_PARSE_FAILED', ['concept' => $conceptName, 'reason' => $result['message']]);
            deepParseSendStreamEvent('error', ['code' => 'LLM_REQUEST_FAILED', 'message' => $result['message'] ?? '大模型调用失败']);
            exit;
        }

        $ledger = new AILedgerService($pdo);
        $ledger->record('deep_parse', $userId);

        $deepExplanation = (string) $result['data'];
        $deepReasoning   = isset($result['reasoning']) ? (string) $result['reasoning'] : '';
        $repo->saveDeepExplanation((int) $row['id'], $deepExplanation);

        AppLogger::info('AI_DEEP_PARSE_SUCCESS', ['concept' => $conceptName]);

        deepParseSendStreamEvent('done', [
            'keyword'          => $conceptName,
            'deep_explanation' => $deepExplanation,
            'reasoning'        => $deepReasoning,
            'cached'           => false,
        ]);
        exit;
    }

    // 非流式
    $result = $llmClient->generateDeepExplanation($conceptName, $chainCsv);

    if (!is_array($result) || !isset($result['status'])) {
        throw new RuntimeException('大模型返回格式异常');
    }

    if ($result['status'] === 'error') {
        AppLogger::warning('AI_DEEP_PARSE_FAILED', ['concept' => $conceptName, 'reason' => $result['message']]);
        Response::error('LLM_REQUEST_FAILED', $result['message'] ?? '大模型调用失败');
    }

    $ledger = new AILedgerService($pdo);
    $ledger->record('deep_parse', $userId);

    $deepExplanation = (string) $result['data'];
    $repo->saveDeepExplanation((int) $row['id'], $deepExplanation);

    AppLogger::info('AI_DEEP_PARSE_SUCCESS', ['concept' => $conceptName]);

    Response::success([
        'keyword'          => $conceptName,
        'deep_explanation' => $deepExplanation,
        'cached'           => false,
    ], 'AI生成成功');

} catch (Throwable $exception) {
    AppLogger::error('DEEP_PARSE_FAILED', [
        'message' => $exception->getMessage(),
        'trace'   => $exception->getTraceAsString(),
    ]);
    if ($streamRequested && $streamStarted) {
        deepParseSendStreamEvent('error', ['code' => 'SERVER_ERROR', 'message' => '深度解析失败，请稍后重试']);
        exit;
    }
    Response::error('SERVER_ERROR', '深度解析失败，请稍后重试', 500, AppConfig::isDebug() ? $exception->getMessage() : null);
}

function deepParseStartStream(): void {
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

function deepParseSendStreamEvent(string $event, array $data): void {
    if (function_exists('connection_aborted') && connection_aborted()) {
        return;
    }
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n\n";
    @ob_flush();
    @flush();
}
