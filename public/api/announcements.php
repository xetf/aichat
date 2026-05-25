<?php
/**
 * @file announcements.php
 * @brief 前端公告接口 — 获取最新活跃公告 + 标记已读
 * @method GET  ?action=latest  返回最新活跃公告及是否已读
 * @method POST {action:"view", announcement_id:N}  标记已读
 */

require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/classes/SessionManager.php';
require_once __DIR__ . '/classes/Database.php';

SessionManager::start();
$userId = SessionManager::getUserId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $pdo = Database::getInstance()->getPDO();

    // 最新一条活跃公告（按 platform 过滤，默认 pc）
    $platform = in_array(trim($_GET['platform'] ?? ''), ['pc', 'mobile'], true)
        ? trim($_GET['platform']) : 'pc';
    $stmt = $pdo->prepare("SELECT * FROM announcements WHERE is_active = 1 AND platform = :p ORDER BY id DESC LIMIT 1");
    $stmt->execute([':p' => $platform]);
    $ann = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$ann) {
        Response::success(['announcement' => null, 'viewed' => true]);
        exit;
    }

    $viewed = true;
    if ($userId !== null) {
        $chk = $pdo->prepare("SELECT 1 FROM announcement_views WHERE user_id = :uid AND announcement_id = :aid");
        $chk->execute([':uid' => $userId, ':aid' => $ann['id']]);
        $viewed = (bool)$chk->fetch();
    }

    Response::success([
        'announcement' => [
            'id'         => $ann['id'],
            'title'      => $ann['title'],
            'content'    => $ann['content'],
            'created_at' => $ann['created_at'],
        ],
        'viewed' => $viewed,
    ]);
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($userId === null) {
        Response::error('AUTH_REQUIRED', '请先登录', 401);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $aid = (int)($input['announcement_id'] ?? 0);
    $action = $input['action'] ?? '';

    if ($action === 'view' && $aid > 0) {
        $pdo = Database::getInstance()->getPDO();
        $pdo->prepare("INSERT OR IGNORE INTO announcement_views (user_id, announcement_id, viewed_at) VALUES (:uid, :aid, :n)")
           ->execute([':uid' => $userId, ':aid' => $aid, ':n' => date('Y-m-d H:i:s')]);
        Response::success(null, 'ok');
    } else {
        Response::error('INVALID_REQUEST', '无效的操作', 400);
    }
} else {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET/POST', 405);
}
