<?php
/**
 * @file qna-history.php
 * @brief GET 接口：返回当前登录用户对指定概念的全部追问历史
 *
 * @method GET
 * @param  string concept 概念名称
 * @return {"history": [{"role":"user|assistant","content":"...","created_at":"..."}, ...]}
 *
 * 用于"继续追问"旁的📜历史按钮展开时拉取内容。
 * 仅返回当前用户自己的记录（按 user_id 过滤），匿名用户返回空。
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/classes/Database.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持GET请求', 405);
    exit;
}

require_once __DIR__ . '/classes/SessionManager.php';
SessionManager::start();

$userId = SessionManager::getUserId();
if ($userId === null) {
    // 匿名用户没有个人追问历史，返回空集合（而不是报错），方便前端直接渲染
    Response::success(['history' => []], '未登录');
    exit;
}

$concept = isset($_GET['concept']) ? trim($_GET['concept']) : '';
if ($concept === '') {
    Response::error('VALIDATION_FAILED', '概念名称不能为空', 400);
    exit;
}

require_once __DIR__ . '/classes/ChainSignature.php';
$chainArr       = ChainSignature::fromRequest($_GET['chain'] ?? '');
$chainSignature = ChainSignature::compute($chainArr);

try {
    $pdo = Database::getInstance()->getPDO();
    // 仅返回当前链路下的历史（避免不同链路串味）
    $stmt = $pdo->prepare(
        'SELECT role, content, reasoning_content, created_at
         FROM qna_logs
         WHERE keyword = :keyword AND user_id = :uid AND chain_signature = :sig
         ORDER BY id ASC'
    );
    $stmt->execute([
        'keyword' => $concept,
        'uid'     => (int) $userId,
        'sig'     => $chainSignature,
    ]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    Response::success([
        'concept' => $concept,
        'history' => $rows ?: [],
    ], '获取成功');

} catch (Throwable $e) {
    AppLogger::error('QNA_HISTORY_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '获取追问历史失败', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
