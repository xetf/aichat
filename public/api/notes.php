<?php
/**
 * @file notes.php
 * @brief 学习笔记接口 - 支持已登录用户和匿名用户两种模式
 *        已登录时通过 Session 获取 user_id 归属笔记
 *        未登录时使用 X-Client-Id 匿名身份标识
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * @method GET    获取笔记（支持单条或列表）
 *   - ?keyword=xxx     → 获取某概念的笔记
 *   - 无参数           → 获取所有笔记列表
 * @method POST   保存/更新笔记（JSON body: { keyword, note_content }）
 * @method DELETE  删除笔记（JSON body: { keyword } 或 ?id=xxx）
 */

// 加载 bootstrap（统一初始化入口）
require_once __DIR__ . '/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Client-Id');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// 加载业务依赖
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/RequestContext.php';
require_once __DIR__ . '/classes/NoteRepository.php';
require_once __DIR__ . '/classes/SessionManager.php';

// 登录鉴权
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

try {
    // 确定当前身份（已登录优先，否则匿名）
    $currentUser = SessionManager::getCurrentUser();
    if ($currentUser && isset($currentUser['id'])) {
        $ownerId = (string) $currentUser['id'];
        $ownerType = 'user';
    } else {
        // 尝试获取匿名身份标识（未传 X-Client-Id 时给一个默认值，避免直接 400）
        try {
            $ownerId = RequestContext::getClientId();
        } catch (InvalidArgumentException $e) {
            $ownerId = 'unknown_anonymous';
        }
        $ownerType = 'anonymous';
    }

    $noteRepository = new NoteRepository(Database::getInstance()->getPDO());

    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            handleGet($noteRepository, $ownerId, $ownerType);
            break;

        case 'POST':
            handlePost($noteRepository, $ownerId, $ownerType);
            break;

        case 'DELETE':
            handleDelete($noteRepository, $ownerId, $ownerType);
            break;

        default:
            Response::error('METHOD_NOT_ALLOWED', '不支持的请求方法', 405);
    }
} catch (InvalidArgumentException $exception) {
    Response::error('VALIDATION_FAILED', $exception->getMessage(), 400);
} catch (Exception $exception) {
    AppLogger::error('NOTES_ERROR', ['message' => $exception->getMessage()]);
    Response::error('SERVER_ERROR', '笔记操作失败，请稍后重试', 500, AppConfig::isDebug() ? $exception->getMessage() : null);
}

// ---- 内部处理函数 ----

/**
 * 处理 GET 请求：获取笔记
 *
 * @param NoteRepository $repo      笔记仓储
 * @param string         $ownerId   所有者 ID
 * @param string         $ownerType 所有者类型
 */
function handleGet(NoteRepository $repo, $ownerId, $ownerType) {
    // 带 keyword 参数 → 返回单条笔记
    $keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';

    if ($keyword !== '') {
        $note = $repo->findByOwnerAndKeyword($ownerId, $ownerType, $keyword);

        if ($note !== null) {
            Response::success([
                'note'       => $note,
                'has_note'   => true,
                'owner_type' => $ownerType
            ], '获取笔记成功');
        } else {
            Response::success([
                'note'       => null,
                'has_note'   => false,
                'owner_type' => $ownerType
            ], '暂无笔记');
        }
        return;
    }

    // 不带参数 → 返回笔记列表
    $limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 50;
    $offset = filter_input(INPUT_GET, 'offset', FILTER_VALIDATE_INT) ?: 0;
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);

    $notes = $repo->listByOwner($ownerId, $ownerType, $limit, $offset);
    $total = $repo->countByOwner($ownerId, $ownerType);

    Response::success([
        'notes'      => $notes,
        'count'      => count($notes),
        'total'      => $total,
        'owner_type' => $ownerType
    ], '获取笔记列表成功');
}

/**
 * 处理 POST 请求：保存/更新笔记
 *
 * @param NoteRepository $repo      笔记仓储
 * @param string         $ownerId   所有者 ID
 * @param string         $ownerType 所有者类型
 */
function handlePost(NoteRepository $repo, $ownerId, $ownerType) {
    $input = RequestContext::readJsonBody();

    $keyword = isset($input['keyword']) ? trim($input['keyword']) : '';
    $noteContent = isset($input['note_content']) ? $input['note_content'] : '';

    if ($keyword === '') {
        Response::error('VALIDATION_FAILED', '概念名称不能为空', 400);
        return;
    }

    // 笔记内容长度限制（防止滥用，上限约 2 万字）
    // 兼容性处理：优先使用 mb_strlen，回退 strlen
    $contentLength = function_exists('mb_strlen')
        ? mb_strlen($noteContent, 'UTF-8')
        : strlen($noteContent);
    if ($contentLength > 20000) {
        Response::error('VALIDATION_FAILED', '笔记内容过长（最大 20000 字符）', 400);
        return;
    }

    // 验证概念是否存在（可选：允许对任意概念记笔记，不一定在库中）
    // 这里不做强制校验，用户可以对任何概念记笔记

    $savedNote = $repo->save($ownerId, $ownerType, $keyword, $noteContent);

    Response::success([
        'note'       => $savedNote,
        'owner_type' => $ownerType
    ], '笔记保存成功');
}

/**
 * 处理 DELETE 请求：删除笔记
 *
 * @param NoteRepository $repo      笔记仓储
 * @param string         $ownerId   所有者 ID
 * @param string         $ownerType 所有者类型
 */
function handleDelete(NoteRepository $repo, $ownerId, $ownerType) {
    // 方式1：通过 ID 删除
    $noteId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

    if ($noteId) {
        $success = $repo->remove($noteId, $ownerId, $ownerType);
        Response::success([
            'id'      => $noteId,
            'removed' => $success
        ], $success ? '笔记已删除' : '笔记不存在或无权限删除');
        return;
    }

    // 方式2：通过 keyword 删除（JSON body）
    $input = RequestContext::readJsonBody();
    $keyword = isset($input['keyword']) ? trim($input['keyword']) : '';

    if ($keyword === '') {
        Response::error('VALIDATION_FAILED', '删除笔记时缺少概念关键字或笔记ID', 400);
        return;
    }

    // 先查找到笔记 ID
    $note = $repo->findByOwnerAndKeyword($ownerId, $ownerType, $keyword);

    if ($note === null) {
        Response::success([
            'keyword' => $keyword,
            'removed' => false
        ], '未找到该笔记');
        return;
    }

    $success = $repo->remove($note['id'], $ownerId, $ownerType);

    Response::success([
        'keyword' => $keyword,
        'removed' => $success
    ], $success ? '笔记已删除' : '删除失败');
}
