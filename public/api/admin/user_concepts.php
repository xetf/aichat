<?php
/**
 * @file user_concepts.php
 * @brief Admin API：单用户视角的概念管理
 *
 * GET  /api/admin/user_concepts.php?user_id=N
 *      返回该用户「探索过」的概念清单（来自 user_history 去重）
 *
 * POST /api/admin/user_concepts.php
 *      Body: { user_id, action, keywords[] }
 *      action:
 *        - remove_history : 仅清除该用户的 user_history 关联（不影响概念本体，也不影响其他用户）
 *        - delete_concept : 物理删除概念（复用 concepts_batch 级联逻辑，影响全库；super_admin 限定）
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/SessionManager.php';
require_once __DIR__ . '/../classes/Database.php';

Permission::requireRole(['content_admin', 'super_admin']);

$pdo = Database::getInstance()->getPDO();
$method = $_SERVER['REQUEST_METHOD'];
$currentUserId = SessionManager::getUserId();
$currentUserRole = SessionManager::getRole();

if ($method === 'GET') {
    $userId = (int)($_GET['user_id'] ?? 0);
    if ($userId <= 0) {
        Response::error('VALIDATION_FAILED', 'user_id 必填', 400);
        exit;
    }

    // 校验用户存在
    $chk = $pdo->prepare("SELECT id, username FROM users WHERE id = :id");
    $chk->execute([':id' => $userId]);
    $target = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        Response::error('NOT_FOUND', '用户不存在', 404);
        exit;
    }

    // 该用户探索过的 keyword 去重清单 + 浏览次数 + 最后访问时间 + 是否仍在 concept_nodes + status
    $sql = "
        SELECT
            uh.keyword                                  AS keyword,
            COUNT(*)                                    AS view_count,
            MAX(uh.viewed_at)                           AS last_viewed_at,
            CASE WHEN cn.keyword IS NULL THEN 0 ELSE 1 END AS exists_in_nodes,
            COALESCE(cm.status, 'published')            AS status
        FROM user_history uh
        LEFT JOIN concept_nodes cn ON cn.keyword = uh.keyword
        LEFT JOIN concept_metadata cm ON cm.keyword = uh.keyword
        WHERE uh.user_id = :uid AND uh.owner_type = 'user'
        GROUP BY uh.keyword
        ORDER BY MAX(uh.viewed_at) DESC
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':uid' => $userId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    Response::success([
        'user_id'  => $userId,
        'username' => $target['username'],
        'count'    => count($rows),
        'concepts' => $rows,
    ], '获取用户探索记录成功');
    exit;
}

if ($method !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET 或 POST', 405);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$userId   = (int)($input['user_id'] ?? 0);
$action   = trim($input['action'] ?? '');
$keywords = $input['keywords'] ?? [];

if ($userId <= 0) {
    Response::error('VALIDATION_FAILED', 'user_id 必填', 400);
    exit;
}
if (!is_array($keywords) || empty($keywords)) {
    Response::error('INVALID_REQUEST', '请选择至少一个概念', 400);
    exit;
}
if (!in_array($action, ['remove_history', 'delete_concept'], true)) {
    Response::error('INVALID_REQUEST', '不支持的操作: ' . $action, 400);
    exit;
}

// delete_concept 影响全库，仅超级管理员可执行
if ($action === 'delete_concept' && $currentUserRole !== 'super_admin') {
    Response::error('PERMISSION_DENIED', '物理删除概念仅限超级管理员', 403);
    exit;
}

// 校验用户存在
$chk = $pdo->prepare("SELECT id FROM users WHERE id = :id");
$chk->execute([':id' => $userId]);
if (!$chk->fetch()) {
    Response::error('NOT_FOUND', '用户不存在', 404);
    exit;
}

$pdo->beginTransaction();
try {
    $done = 0;
    $failed = [];

    foreach ($keywords as $kw) {
        $kw = trim($kw);
        if ($kw === '') {
            $failed[] = ['keyword' => $kw, 'reason' => '空值'];
            continue;
        }

        if ($action === 'remove_history') {
            $stmt = $pdo->prepare("DELETE FROM user_history WHERE user_id = :uid AND owner_type = 'user' AND keyword = :k");
            $stmt->execute([':uid' => $userId, ':k' => $kw]);
            if ($stmt->rowCount() > 0) {
                $done++;
            } else {
                $failed[] = ['keyword' => $kw, 'reason' => '该用户无此关联'];
            }
        } else {
            // 物理删除：复用 concepts_batch 的级联清理顺序
            $pdo->prepare("DELETE FROM concept_discoveries WHERE keyword = :k")->execute([':k' => $kw]);
            $pdo->prepare("DELETE FROM concept_metadata WHERE keyword = :k")->execute([':k' => $kw]);
            $pdo->prepare("DELETE FROM concept_relations WHERE source_keyword = :k OR target_keyword = :k")->execute([':k' => $kw]);
            $pdo->prepare("DELETE FROM user_history WHERE keyword = :k")->execute([':k' => $kw]);
            $stmt = $pdo->prepare("DELETE FROM concept_nodes WHERE keyword = :k");
            $stmt->execute([':k' => $kw]);
            if ($stmt->rowCount() > 0) {
                $done++;
            } else {
                $failed[] = ['keyword' => $kw, 'reason' => '概念不存在'];
            }
        }
    }

    $pdo->commit();

    AppLogger::info('ADMIN_USER_CONCEPT_' . strtoupper($action), [
        'operator' => $currentUserId,
        'target_user' => $userId,
        'count' => $done,
        'keywords' => $keywords,
    ]);

    $msgPrefix = $action === 'remove_history' ? '已解除关联' : '已彻底删除';
    Response::success([
        'done'   => $done,
        'failed' => $failed,
    ], "{$msgPrefix} {$done} 个" . (count($failed) ? '，失败 ' . count($failed) . ' 个' : ''));
} catch (Exception $e) {
    $pdo->rollBack();
    AppLogger::error('ADMIN_USER_CONCEPT_ERROR', [
        'message' => $e->getMessage(),
        'action'  => $action,
        'target'  => $userId,
    ]);
    Response::error('SERVER_ERROR', '操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
