<?php
/**
 * @file history.php
 * @brief 浏览历史 API
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * GET    /api/history.php                  → 获取当前用户/匿名历史列表
 * POST   /api/history.php                  → 记录一条浏览历史
 * DELETE /api/history.php?id=xxx           → 按 user_history.id 删除单条明细
 * DELETE /api/history.php?keyword=xxx      → 按 keyword 抹除（含明细 + 聚合）
 * DELETE /api/history.php?clear=1          → 清空全部历史
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/HistoryRepository.php';
require_once __DIR__ . '/classes/SessionManager.php';
require_once __DIR__ . '/classes/RequestContext.php';

// 登录鉴权
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Client-Id');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $historyRepo = new HistoryRepository(Database::getInstance()->getPDO());

    // 确定当前身份（已登录优先，否则匿名）
    $currentUser = SessionManager::getCurrentUser();
    if ($currentUser && isset($currentUser['id'])) {
        $ownerId = (string) $currentUser['id'];
        $ownerType = 'user';
    } else {
        $ownerId = RequestContext::getClientId();
        $ownerType = 'anonymous';
    }

    switch ($method) {
        case 'GET':
            handleGet($historyRepo, $ownerId, $ownerType);
            break;

        case 'POST':
            handlePost($historyRepo, $ownerId, $ownerType);
            break;

        case 'DELETE':
            handleDelete($historyRepo, $ownerId, $ownerType);
            break;

        default:
            Response::error('METHOD_NOT_ALLOWED', '不支持的请求方法');
    }
} catch (InvalidArgumentException $exception) {
    Response::error('VALIDATION_FAILED', $exception->getMessage(), 400);
} catch (Exception $exception) {
    AppLogger::error('HISTORY_ERROR', ['message' => $exception->getMessage()]);
    Response::error('SERVER_ERROR', '浏览历史操作失败，请稍后重试', 500, AppConfig::isDebug() ? $exception->getMessage() : null);
}

// ---- 内部处理函数 ----

function handleGet(HistoryRepository $repo, $ownerId, $ownerType) {
    $limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 50;
    $offset = filter_input(INPUT_GET, 'offset', FILTER_VALIDATE_INT) ?: 0;
    $unique = filter_input(INPUT_GET, 'unique', FILTER_VALIDATE_BOOLEAN) ?: false;

    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);

    if ($unique) {
        $records = $repo->listRecentUnique($ownerId, $ownerType, $limit);
    } else {
        $records = $repo->listByOwner($ownerId, $ownerType, $limit, $offset);
    }

    Response::success([
        'records' => $records,
        'owner_type' => $ownerType
    ], '获取浏览历史成功');
}

function handlePost(HistoryRepository $repo, $ownerId, $ownerType) {
    $input = json_decode(file_get_contents('php://input'), true);

    $keyword = isset($input['keyword']) ? trim($input['keyword']) : '';
    $source = isset($input['source']) ? trim($input['source']) : 'node';

    if (empty($keyword)) {
        Response::error('INVALID_KEYWORD', '概念名称不能为空');
        return;
    }

    // 来源白名单
    $validSources = ['node', 'branch', 'search', 'favorite', 'history'];
    if (!in_array($source, $validSources, true)) {
        $source = 'node';
    }

    $success = $repo->record($ownerId, $ownerType, $keyword, $source);

    if ($success) {
        Response::success(null, '浏览历史已记录');
    } else {
        Response::error('RECORD_FAIL', '记录浏览历史失败');
    }
}

function handleDelete(HistoryRepository $repo, $ownerId, $ownerType) {
    $clearAll = filter_input(INPUT_GET, 'clear', FILTER_VALIDATE_BOOLEAN) ?: false;

    if ($clearAll) {
        $repo->clearByOwner($ownerId, $ownerType);
        Response::success(null, '浏览历史已清空');
        return;
    }

    // 按 keyword 抹除：同时清 user_history 与 user_progress
    $keyword = isset($_GET['keyword']) ? trim((string) $_GET['keyword']) : '';
    if ($keyword !== '') {
        $success = $repo->removeByKeyword($ownerId, $ownerType, $keyword);
        if ($success) {
            Response::success(null, '历史记录已删除');
        } else {
            Response::error('DELETE_FAIL', '删除失败，记录不存在或无权限');
        }
        return;
    }

    $historyId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if (!$historyId) {
        Response::error('INVALID_ID', '缺少历史记录ID');
        return;
    }

    $success = $repo->remove($historyId, $ownerId, $ownerType);

    if ($success) {
        Response::success(null, '历史记录已删除');
    } else {
        Response::error('DELETE_FAIL', '删除失败，记录不存在或无权限');
    }
}
