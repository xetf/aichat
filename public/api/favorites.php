<?php
/**
 * @file favorites.php
 * @brief 收藏接口 - 支持已登录用户和匿名用户两种模式
 *        已登录时通过 Session 获取 user_id 归属收藏
 *        未登录时使用 X-Client-Id 匿名身份标识
 * @author Marx-Nexus Team
 * @version 3.0.0
 *
 * @method GET    获取收藏列表
 * @method POST   新增收藏
 * @method DELETE  移除收藏
 * @header X-Client-Id 匿名身份标识（仅未登录时需要）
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
require_once __DIR__ . '/classes/FavoriteRepository.php';
require_once __DIR__ . '/classes/SessionManager.php';

// 登录鉴权
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

try {
    // 优先级：已登录用 user_id，未登录用 client_id
    $currentUser = SessionManager::getCurrentUser();
    if ($currentUser && isset($currentUser['id'])) {
        // 已登录：使用 user_id + owner_type='user'
        $ownerId = (string) $currentUser['id'];
        $ownerType = 'user';
    } else {
        // 未登录：使用匿名 client_id
        $ownerId = RequestContext::getClientId();
        $ownerType = 'anonymous';
    }

    $database = Database::getInstance();
    $favoriteRepository = new FavoriteRepository($database->getPDO());

    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            $items = $favoriteRepository->listByOwner($ownerId, $ownerType);
            Response::success([
                'count' => count($items),
                'items' => $items,
                'owner_type' => $ownerType
            ], '获取收藏列表成功');
            break;

        case 'POST':
            $inputData = RequestContext::readJsonBody();
            $keyword = isset($inputData['keyword']) ? trim((string) $inputData['keyword']) : '';
            $sourceType = isset($inputData['source_type']) ? (string)$inputData['source_type'] : 'home';
            if ($sourceType !== 'learning_path') {
                $sourceType = 'home';
            }
            $pathId = isset($inputData['path_id']) ? (int)$inputData['path_id'] : null;
            $itemId = isset($inputData['item_id']) ? (int)$inputData['item_id'] : null;

            if ($keyword === '') {
                Response::error('VALIDATION_FAILED', '收藏的概念不能为空', 400);
            }

            // 概念存在性校验：按来源分别校验
            //  home          → 必须在 concept_nodes 中
            //  learning_path → 必须在 learning_concepts 中且属于当前用户 + 该 path_id/item_id
            if ($sourceType === 'learning_path') {
                if ($ownerType !== 'user' || !$pathId || !$itemId) {
                    Response::error('VALIDATION_FAILED', '学习规划收藏需要登录且提供 path_id/item_id', 400);
                }
                $stmt = $database->getPDO()->prepare(
                    'SELECT 1 FROM learning_concepts
                     WHERE user_id = :uid AND path_id = :pid AND item_id = :iid AND keyword = :kw
                     LIMIT 1'
                );
                $stmt->execute([
                    'uid' => (int)$ownerId,
                    'pid' => $pathId,
                    'iid' => $itemId,
                    'kw'  => $keyword
                ]);
                if ($stmt->fetchColumn() === false) {
                    Response::error('CONCEPT_NOT_FOUND', '该学习概念不存在或无权访问', 404);
                }
            } else {
                // home：先查全局，再兜底当前用户的学习概念（兼容用户从首页打开学习概念再收藏的场景）
                $conceptExists = $database->queryConcept($keyword) !== null;
                if (!$conceptExists && $ownerType === 'user') {
                    $stmt = $database->getPDO()->prepare(
                        'SELECT 1 FROM learning_concepts WHERE user_id = :uid AND keyword = :kw LIMIT 1'
                    );
                    $stmt->execute(['uid' => (int)$ownerId, 'kw' => $keyword]);
                    $conceptExists = $stmt->fetchColumn() !== false;
                }
                if (!$conceptExists) {
                    Response::error('CONCEPT_NOT_FOUND', '概念不存在，无法加入收藏', 404);
                }
            }

            $favoriteItem = $favoriteRepository->addTyped(
                $ownerId, $ownerType, $keyword, $sourceType,
                $sourceType === 'learning_path' ? $pathId : null,
                $sourceType === 'learning_path' ? $itemId : null
            );
            Response::success([
                'item'         => $favoriteItem,
                'is_favorited' => true,
                'owner_type'   => $ownerType,
                'source_type'  => $sourceType
            ], '收藏成功');
            break;

        case 'DELETE':
            $inputData = RequestContext::readJsonBody();
            $keyword = isset($inputData['keyword']) ? trim((string) $inputData['keyword']) : '';
            $sourceType = isset($inputData['source_type']) ? (string)$inputData['source_type'] : 'home';
            if ($sourceType !== 'learning_path') {
                $sourceType = 'home';
            }

            if ($keyword === '') {
                Response::error('VALIDATION_FAILED', '取消收藏时缺少概念关键字', 400);
            }

            $wasRemoved = $favoriteRepository->removeTyped($ownerId, $ownerType, $keyword, $sourceType);
            Response::success([
                'keyword'      => $keyword,
                'removed'      => $wasRemoved,
                'is_favorited' => false,
                'owner_type'   => $ownerType,
                'source_type'  => $sourceType
            ], $wasRemoved ? '已取消收藏' : '未找到该收藏记录');
            break;

        default:
            Response::error('METHOD_NOT_ALLOWED', '不支持的请求方法', 405);
    }
} catch (InvalidArgumentException $exception) {
    Response::error('VALIDATION_FAILED', $exception->getMessage(), 400);
} catch (Exception $exception) {
    AppLogger::error('FAVORITES_ERROR', ['message' => $exception->getMessage()]);
    Response::error('SERVER_ERROR', '收藏操作失败，请稍后重试', 500, AppConfig::isDebug() ? $exception->getMessage() : null);
}
