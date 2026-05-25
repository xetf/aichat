<?php
/**
 * @file learning-path.php
 * @brief 学习路径 API 入口 — 多轮对话规划 + 确认入库 + 列表查询 + 删除
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 接口清单：
 *   POST   /api/learning-path.php          发送消息（对话/确认）
 *   GET    /api/learning-path.php?list=1   获取路径列表
 *   GET    /api/learning-path.php?id=XX    获取单条路径详情
 *   DELETE /api/learning-path.php?id=XX    删除一条路径
 *
 * POST body（JSON）:
 *   - { "action": "chat", "message": "...", "history": [...], "context_keyword": "" }
 *   - { "action": "confirm", "path_data": {...}, "title": "", "goal": "" }
 */

require_once __DIR__ . '/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Client-Id');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/LLMClient.php';
require_once __DIR__ . '/classes/LearningPathRepository.php';
require_once __DIR__ . '/classes/LearningPathSessionRepository.php';
require_once __DIR__ . '/classes/AuthService.php';
require_once __DIR__ . '/classes/SessionManager.php';

// ============================================================
// 权限校验：仅登录用户可使用学习路径功能
// ============================================================

$userId = SessionManager::getUserId();

if (!$userId) {
    Response::error('AUTH_REQUIRED', '请先登录后再使用学习路径功能', 401);
}

$db = Database::getInstance();
$pathRepo = new LearningPathRepository($db->getPDO());
$sessionRepo = new LearningPathSessionRepository($db->getPDO());
$llmClient = LLMClient::getInstance();

// 学习路径对话不再设硬性轮次上限；由 ai.daily_user_limit 做每日兜底。

try {
    $method = $_SERVER['REQUEST_METHOD'];

    // ---- GET：列表或详情 ----
    if ($method === 'GET') {
        handleGet($pathRepo, $userId);
        return;
    }

    // ---- DELETE：删除 ----
    if ($method === 'DELETE') {
        handleDelete($pathRepo, $userId);
        return;
    }

    // ---- POST：对话或确认 ----
    if ($method === 'POST') {
        handlePost($llmClient, $pathRepo, $sessionRepo, $userId);
        return;
    }

    Response::error('METHOD_NOT_ALLOWED', '不支持的请求方法', 405);

} catch (Exception $e) {
    AppLogger::error('LEARNING_PATH_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '学习路径服务异常，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

// ============================================================
// 处理函数
// ============================================================

/**
 * GET 请求处理：列表 或 单条详情
 */
function handlePost($llmClient, $pathRepo, $sessionRepo, $userId) {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true);

    if (!$data || !isset($data['action'])) {
        Response::error('VALIDATION_FAILED', '缺少 action 参数');
    }

    $action = $data['action'];

    switch ($action) {
        case 'chat':
            if (!empty($data['stream'])) {
                handleChatStreamAction($llmClient, $pathRepo, $sessionRepo, $data, $userId);
            } else {
                handleChatAction($llmClient, $pathRepo, $sessionRepo, $data, $userId);
            }
            break;

        case 'confirm':
            handleConfirmAction($pathRepo, $sessionRepo, $data, $userId);
            break;

        case 'list_drafts':
            handleListDraftsAction($sessionRepo, $userId);
            break;

        case 'get_draft':
            handleGetDraftAction($sessionRepo, $data, $userId);
            break;

        case 'delete_draft':
            handleDeleteDraftAction($sessionRepo, $data, $userId);
            break;

        default:
            Response::error('VALIDATION_FAILED', '未知操作: ' . $action);
    }
}

/**
 * 对话模式：用户发送消息 → AI 回复（可能携带 path_data）
 */
function handleChatAction($llmClient, $pathRepo, $sessionRepo, $data, $userId) {
    // 注意：之前这里加过 ignore_user_abort(true)，但配合 php -S 单线程会让客户端
    // 关闭面板后整个站点卡到 curl 返回为止（每次最多 5 分钟）。所以这里不再 keep-alive：
    //   - 客户端 abort → PHP 在 echo 时检测到 connection_aborted 立刻退出
    //   - 每轮 AI 成功后才会调用 updateMessagesAndPath，未完成的本轮丢弃即可（前几轮草稿已落地）
    $message = trim($data['message'] ?? '');
    if (empty($message)) {
        Response::error('VALIDATION_FAILED', '消息内容不能为空');
    }

    // 历史消息（前端维护，后端透传给 LLM）
    $history = $data['history'] ?? [];

    // 可选的上下文概念
    $contextKeyword = trim($data['context_keyword'] ?? '');

    $mode = ($data['mode'] ?? 'standard') === 'ultra_detail' ? 'ultra_detail' : 'standard';
    $sourcePathId = (int)($data['source_path_id'] ?? 0);
    $sessionId = (int)($data['session_id'] ?? 0);
    $sourcePath = [];

    if ($mode === 'ultra_detail') {
        if ($sourcePathId <= 0) {
            Response::error('VALIDATION_FAILED', '缺少原学习路径 ID');
        }

        $sourcePath = $pathRepo->findById($sourcePathId, $userId);
        if (!$sourcePath) {
            Response::error('NOT_FOUND', '原学习路径不存在或无权访问', 404);
        }
    }

    // 将当前用户消息追加到历史末尾
    $fullHistory = array_merge($history, [
        ['role' => 'user', 'content' => $message]
    ]);

    // 强制每用户每日 AI 总调用上限（含全部 type 之和）
    require_once __DIR__ . '/classes/AuthService.php';
    AuthService::enforceDailyUserLimit((int)$userId);

    // 记录 AI 调用账本
    require_once __DIR__ . '/classes/AILedgerService.php';
    $callLedger = new AILedgerService(Database::getInstance()->getPDO());
    $callLedger->record('learning_path', $userId);

    // 调用 AI
    $result = $llmClient->generatePathChat($fullHistory, $contextKeyword, $mode, $sourcePath);

    if ($result['status'] === 'error') {
        AppLogger::warning('PATH_CHAT_AI_FAIL', ['reason' => $result['message']]);
        Response::error('LLM_REQUEST_FAILED', $result['message']);
    }

    $aiData = $result['data'];
    if ($aiData['path_data'] !== null && $mode === 'ultra_detail') {
        $aiData['path_data']['path_type'] = 'ultra_detail';
        $aiData['path_data']['parent_path_id'] = $sourcePathId;
    }

    $completeMessages = array_merge($fullHistory, [
        ['role' => 'assistant', 'content' => (string)$aiData['reply']]
    ]);

    // 草稿持久化：本轮 AI 成功后，整段对话历史 + 最新方案写入会话
    if ($sessionId <= 0) {
        $sessionId = $sessionRepo->createDraft((int)$userId, $mode, $sourcePathId > 0 ? $sourcePathId : null);
    }
    // 不把 path_data.title 写进 row.title，让 hydrate 优先用"用户最早的诉求"作为草稿标题
    $sessionRepo->updateMessagesAndPath((int)$sessionId, (int)$userId, $completeMessages, $aiData['path_data'], null);

    $responseData = [
        'reply'     => $aiData['reply'],
        'path_data'  => $aiData['path_data'],
        'round_used' => count($fullHistory),
        'mode'       => $mode,
        'session_id' => $sessionId,
    ];

    // 如果 AI 返回了路径数据，做关键词存在性预检
    if ($aiData['path_data'] !== null && isset($aiData['path_data']['items'])) {
        $db = Database::getInstance();
        $keywords = array_column($aiData['path_data']['items'], 'keyword');
        $repo = new LearningPathRepository($db->getPDO());
        $responseData['keyword_exists'] = $repo->checkKeywordsExist($keywords);
    }

    Response::success($responseData, 'AI 回复成功');
}

/**
 * 确认模式：用户确认当前方案 → 入库持久化
 */
function handleConfirmAction($pathRepo, $sessionRepo, $data, $userId) {
    $pathData = $data['path_data'] ?? null;
    $sessionId = (int)($data['session_id'] ?? 0);
    if (!$pathData || !isset($pathData['items']) || empty($pathData['items'])) {
        Response::error('VALIDATION_FAILED', '缺少有效的 path_data 数据');
    }

    $title = trim($data['title'] ?? $pathData['title'] ?? '我的学习路线');
    $goal = trim($data['goal'] ?? $pathData['goal'] ?? '');
    $estimatedTime = trim($data['estimated_time'] ?? $pathData['estimated_time'] ?? '');
    $pathType = ($data['path_type'] ?? $pathData['path_type'] ?? 'standard') === 'ultra_detail' ? 'ultra_detail' : 'standard';
    $parentPathId = (int)($data['parent_path_id'] ?? $pathData['parent_path_id'] ?? 0);

    if ($pathType === 'ultra_detail') {
        if ($parentPathId <= 0 || !$pathRepo->userOwnsPath($parentPathId, $userId)) {
            Response::error('VALIDATION_FAILED', '缺少有效的原学习路径');
        }
    } else {
        $parentPathId = null;
    }

    $items = normalizePathItems($pathData['items'], $pathType);
    if (empty($items)) {
        Response::error('VALIDATION_FAILED', '学习路径步骤不能为空');
    }

    AppLogger::info('PATH_CONFIRM', [
        'user_id' => $userId,
        'title' => $title,
        'item_count' => count($items),
        'path_type' => $pathType,
        'parent_path_id' => $parentPathId,
    ]);

    $savedPath = $pathRepo->save($userId, $title, $goal, $estimatedTime, $items, $pathType, $parentPathId);

    // 路径已正式保存：把对应草稿标记为 confirmed，避免列表里继续显示
    if ($sessionId > 0) {
        $sessionRepo->markConfirmed($sessionId, (int)$userId);
    }

    Response::success([
        'path_id' => $savedPath['id'],
        'path' => $savedPath,
        'session_id' => $sessionId > 0 ? $sessionId : null,
    ], '学习路径已保存');
}

/**
 * 列出当前用户所有 draft 状态的草稿（不含 confirmed/abandoned）
 */
function handleListDraftsAction($sessionRepo, $userId) {
    $drafts = $sessionRepo->listDrafts((int)$userId, 50);

    // 列表场景下不需要把整段 messages/path_data 全推下去，瘦一份给前端
    $light = [];
    foreach ($drafts as $draft) {
        $light[] = [
            'id'             => $draft['id'],
            'mode'           => $draft['mode'],
            'source_path_id' => $draft['source_path_id'],
            'title'          => $draft['title'],
            'preview'        => $draft['preview'],
            'last_ai_reply'  => $draft['last_ai_reply'] ?? '',
            'path_title'     => $draft['path_title'] ?? '',
            'message_count'  => $draft['message_count'],
            'has_path_data'  => $draft['has_path_data'],
            'days_idle'      => $draft['days_idle'] ?? 0,
            'updated_at'     => $draft['updated_at'],
            'created_at'     => $draft['created_at'],
        ];
    }

    Response::success(['drafts' => $light], '获取成功');
}

function handleGetDraftAction($sessionRepo, $data, $userId) {
    $sessionId = (int)($data['session_id'] ?? 0);
    if ($sessionId <= 0) {
        Response::error('VALIDATION_FAILED', '缺少 session_id');
    }

    $draft = $sessionRepo->getDraft($sessionId, (int)$userId);
    if (!$draft) {
        Response::error('NOT_FOUND', '草稿不存在或无权访问', 404);
    }

    Response::success(['draft' => $draft], '获取成功');
}

function handleDeleteDraftAction($sessionRepo, $data, $userId) {
    $sessionId = (int)($data['session_id'] ?? 0);
    if ($sessionId <= 0) {
        Response::error('VALIDATION_FAILED', '缺少 session_id');
    }

    $ok = $sessionRepo->delete($sessionId, (int)$userId);
    if (!$ok) {
        Response::error('NOT_FOUND', '草稿不存在或无权删除', 404);
    }

    Response::success(null, '草稿已删除');
}

function normalizePathItems(array $items, string $pathType): array {
    $limit = $pathType === 'ultra_detail' ? 100 : 20;
    $items = array_slice($items, 0, $limit);
    $normalized = [];

    foreach ($items as $item) {
        $keyword = trim((string)($item['keyword'] ?? ''));
        if ($keyword === '') {
            continue;
        }

        $normalized[] = [
            'order' => count($normalized) + 1,
            'keyword' => $keyword,
            'reason' => trim((string)($item['reason'] ?? '')),
        ];
    }

    return $normalized;
}

/**
 * GET 请求：列表 或 详情
 */
function handleGet($pathRepo, $userId) {
    // 列表模式
    if (isset($_GET['list'])) {
        $limit = min((int)($_GET['limit'] ?? 20), 50);
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        $paths = $pathRepo->listByOwner($userId, $limit, $offset);
        Response::success(['paths' => $paths], '获取列表成功');
    }

    // 单条详情模式
    $pathId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($pathId <= 0) {
        Response::error('VALIDATION_FAILED', '缺少 id 参数或格式无效');
    }

    $path = $pathRepo->findById($pathId, $userId);
    if (!$path) {
        Response::error('NOT_FOUND', '学习路径不存在', 404);
    }

    Response::success($path, '获取详情成功');
}

/**
 * DELETE 请求：删除路径
 */
function handleDelete($pathRepo, $userId) {
    $pathId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($pathId <= 0) {
        Response::error('VALIDATION_FAILED', '缺少 id 参数');
    }

    $ok = $pathRepo->remove($pathId, $userId);
    if (!$ok) {
        Response::error('NOT_FOUND', '学习路径不存在或无权删除', 404);
    }

    Response::success(null, '删除成功');
}

// ============================================================
// 流式对话（SSE）
// ============================================================

/**
 * 流式版本的 chat：通过 SSE 逐 token 推送 AI 回复，实时把 path_data 落库。
 *
 * 软退出策略：
 *   - ignore_user_abort(true)：客户端断开后 PHP 仍跑完，保证最终落库
 *   - 但每个 delta 检测 connection_aborted；断开后只允许再跑 PATH_STREAM_GRACE_SECONDS 秒
 *   - 超过 GRACE 后 onDelta throw → sendMessagesStreamRequest 捕获并终止 cURL → 请求自然结束
 *   - 防止 php -S 单线程被 5 分钟卡死
 *
 * 落库节奏：
 *   - 每秒最多一次 messages_json 增量更新（不阻塞 SSE）
 *   - path_json 完整提取的瞬间立即触发一次完整落库（保证 path_data 不丢）
 *   - 流结束后再做一次最终落库
 */
function handleChatStreamAction($llmClient, $pathRepo, $sessionRepo, $data, $userId) {
    $message = trim($data['message'] ?? '');
    if (empty($message)) {
        Response::error('VALIDATION_FAILED', '消息内容不能为空');
    }

    $history        = $data['history'] ?? [];
    $contextKeyword = trim($data['context_keyword'] ?? '');
    $mode           = ($data['mode'] ?? 'standard') === 'ultra_detail' ? 'ultra_detail' : 'standard';
    $sourcePathId   = (int)($data['source_path_id'] ?? 0);
    $sessionId      = (int)($data['session_id'] ?? 0);
    $sourcePath     = [];

    if ($mode === 'ultra_detail') {
        if ($sourcePathId <= 0) {
            Response::error('VALIDATION_FAILED', '缺少原学习路径 ID');
        }
        $sourcePath = $pathRepo->findById($sourcePathId, $userId);
        if (!$sourcePath) {
            Response::error('NOT_FOUND', '原学习路径不存在或无权访问', 404);
        }
    }

    // 把当前用户消息追加进历史，作为持久化的"完整对话"基线
    $fullHistory = array_merge($history, [
        ['role' => 'user', 'content' => $message],
    ]);

    // 强制每用户每日 AI 总调用上限（含全部 type 之和）
    // 必须在 pathStreamStart() 发送 SSE 头之前调用——超限时直接 JSON 错误返回
    require_once __DIR__ . '/classes/AuthService.php';
    AuthService::enforceDailyUserLimit((int)$userId);

    // AI 调用账本（账本永远先记，避免被流式中断绕过统计）
    require_once __DIR__ . '/classes/AILedgerService.php';
    $callLedger = new AILedgerService(Database::getInstance()->getPDO());
    $callLedger->record('learning_path', $userId);

    // 初始化 SSE
    pathStreamStart();

    // 草稿确保存在（流式开始前就建好）
    if ($sessionId <= 0) {
        $sessionId = $sessionRepo->createDraft((int)$userId, $mode, $sourcePathId > 0 ? $sourcePathId : null);
    }

    pathStreamSendEvent('start', [
        'session_id' => $sessionId,
        'mode'       => $mode,
    ]);

    // 软退出 GRACE：客户端断开后 PHP 至多再跑这么多秒，保证 php -S 不会被长时间卡住
    $graceSec = max(5, AppConfig::int('PATH_STREAM_GRACE_SECONDS', 30));
    $clientGoneAt = null;

    // 节流落库（messages_json 增量）
    $accumulatedReply = '';
    $lastSavedAt = microtime(true);
    $persistedPathData = null;

    // 工具：把"目前为止的对话"落库一次（messages 是历史 + 当前 reply 半成品）
    $persistMessages = function () use (&$accumulatedReply, &$persistedPathData, $sessionRepo, $sessionId, $userId, $fullHistory) {
        $completeMessages = array_merge($fullHistory, [
            ['role' => 'assistant', 'content' => (string)$accumulatedReply],
        ]);
        $sessionRepo->updateMessagesAndPath((int)$sessionId, (int)$userId, $completeMessages, $persistedPathData, null);
    };

    // 把 path_data 落库（path_json 完整提取的瞬间触发；之后即使中断也能保留）
    $onPathExtracted = function (array $pathData) use ($mode, $sourcePathId, &$persistedPathData, $persistMessages, $pathRepo) {
        if ($mode === 'ultra_detail') {
            $pathData['path_type'] = 'ultra_detail';
            $pathData['parent_path_id'] = $sourcePathId;
        }
        $persistedPathData = $pathData;
        $persistMessages();

        // 关键词存在性预检（与非流式版本一致）
        $exists = null;
        if (isset($pathData['items'])) {
            $keywords = array_column($pathData['items'], 'keyword');
            $exists = $pathRepo->checkKeywordsExist($keywords);
        }

        // 立即推一个 path 事件给前端（前端可立即显示"已生成方案"角标 + 确认条）
        pathStreamSendEvent('path', [
            'path_data'      => $pathData,
            'keyword_exists' => $exists,
        ]);
    };

    // 每个 delta 触发：推 SSE + 节流落库 + GRACE 检测
    $onDelta = function (string $delta) use (
        &$accumulatedReply, &$lastSavedAt, &$clientGoneAt, $persistMessages, $graceSec
    ) {
        $accumulatedReply .= $delta;

        // 1. 推送 SSE delta（连接还在时）
        pathStreamSendEvent('delta', ['text' => $delta]);

        // 2. 节流落库：每 1 秒最多一次（避免 SQLite 频繁 UPDATE）
        $now = microtime(true);
        if ($now - $lastSavedAt > 1.0) {
            try { $persistMessages(); } catch (\Throwable $e) {
                AppLogger::warning('PATH_STREAM_PERSIST_FAIL', ['msg' => $e->getMessage()]);
            }
            $lastSavedAt = $now;
        }

        // 3. GRACE 检测：客户端断开后只允许再跑 $graceSec 秒
        if (function_exists('connection_aborted') && connection_aborted()) {
            if ($clientGoneAt === null) {
                $clientGoneAt = microtime(true);
            } elseif (microtime(true) - $clientGoneAt > $graceSec) {
                // throw 会被 sendMessagesStreamRequest 内的 try-catch 捕获，进而终止 cURL
                throw new \RuntimeException('PATH_STREAM_GRACE_EXCEEDED');
            }
        }
    };

    // 调用流式 LLM
    $result = $llmClient->streamPathChat($fullHistory, $contextKeyword, $mode, $sourcePath, $onDelta, $onPathExtracted);

    // 收尾：根据 status 决定如何结束
    $aiData = $result['data'] ?? [];
    $reply  = (string)($aiData['reply'] ?? '');
    $pathData = $aiData['path_data'] ?? null;

    // 如果 path 模式是 ultra_detail 且最终拿到了 path_data，确保元字段完整
    if ($pathData !== null && $mode === 'ultra_detail') {
        $pathData['path_type'] = 'ultra_detail';
        $pathData['parent_path_id'] = $sourcePathId;
    }

    // 最终落库一次（覆盖节流期间可能漏掉的最后一秒）
    $accumulatedReply = $reply !== '' ? $reply : $accumulatedReply;
    $persistedPathData = $pathData ?? $persistedPathData;
    try { $persistMessages(); } catch (\Throwable $e) {
        AppLogger::warning('PATH_STREAM_FINAL_PERSIST_FAIL', ['msg' => $e->getMessage()]);
    }

    if ($result['status'] === 'error') {
        AppLogger::warning('PATH_STREAM_AI_FAIL', ['reason' => $result['message'] ?? '']);
        pathStreamSendEvent('error', ['code' => 'LLM_REQUEST_FAILED', 'message' => $result['message'] ?? '大模型调用失败']);
        exit;
    }

    // partial：客户端中断 + GRACE 触发 / 网络中断。如果连接还在，就发 done；否则直接退出。
    // 已经落库的内容（reply 半成品 / path_data）下次"继续探讨"时会从草稿恢复。
    $exists = null;
    if ($persistedPathData !== null && isset($persistedPathData['items'])) {
        $keywords = array_column($persistedPathData['items'], 'keyword');
        $exists = $pathRepo->checkKeywordsExist($keywords);
    }

    pathStreamSendEvent('done', [
        'reply'          => $reply,
        'path_data'      => $persistedPathData,
        'round_used'     => count($fullHistory),
        'mode'           => $mode,
        'session_id'     => $sessionId,
        'keyword_exists' => $exists,
        'partial'        => $result['status'] === 'partial',
    ]);
    exit;
}

/**
 * 启动 SSE：禁用缓冲、设置 SSE 头、ignore_user_abort
 */
function pathStreamStart(): void {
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

/**
 * 推送一个 SSE 事件。客户端断开时跳过 echo，但 PHP 仍继续运行至 LLM/落库完成。
 */
function pathStreamSendEvent(string $event, array $data): void {
    if (function_exists('connection_aborted') && connection_aborted()) {
        return;
    }
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n\n";
    @ob_flush();
    @flush();
}
