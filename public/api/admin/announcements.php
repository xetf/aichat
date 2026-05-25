<?php
/**
 * @file announcements.php
 * @brief Admin API：公告管理 CRUD
 * @method GET           列出所有公告
 * @method POST          新建公告
 * @method PUT           更新公告
 * @method DELETE ?id=1  删除公告
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/SessionManager.php';
require_once __DIR__ . '/../classes/Database.php';

Permission::requireRole(['content_admin', 'super_admin']);

$pdo = Database::getInstance()->getPDO();

function now(): string { return date('Y-m-d H:i:s'); }

try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $platform = trim($_GET['platform'] ?? '');
        if (in_array($platform, ['pc', 'mobile'], true)) {
            $stmt = $pdo->prepare("SELECT * FROM announcements WHERE platform = :p ORDER BY id DESC");
            $stmt->execute([':p' => $platform]);
        } else {
            $stmt = $pdo->query("SELECT * FROM announcements ORDER BY id DESC");
        }
        Response::success(['announcements' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    } elseif ($method === 'DELETE') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) { Response::error('INVALID_REQUEST', '缺少 id', 400); exit; }
        $pdo->prepare("DELETE FROM announcements WHERE id = :id")->execute([':id' => $id]);
        Response::success(null, '公告已删除');
    } elseif ($method === 'PUT') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) { Response::error('INVALID_REQUEST', '缺少 id', 400); exit; }
        $title = trim($input['title'] ?? '');
        $content = trim($input['content'] ?? '');
        $active = isset($input['is_active']) ? (int)$input['is_active'] : 1;
        if ($title === '') { Response::error('VALIDATION_FAILED', '标题不能为空', 400); exit; }
        $platform = in_array(trim($input['platform'] ?? ''), ['pc', 'mobile'], true) ? trim($input['platform']) : 'pc';
        $pdo->prepare("UPDATE announcements SET title=:t, content=:c, is_active=:a, platform=:p, updated_at=:n WHERE id=:id")
            ->execute([':t' => $title, ':c' => $content, ':a' => $active, ':p' => $platform, ':n' => now(), ':id' => $id]);
        Response::success(null, '公告已更新');
    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $title = trim($input['title'] ?? '');
        $content = trim($input['content'] ?? '');
        if ($title === '') { Response::error('VALIDATION_FAILED', '标题不能为空', 400); exit; }
        $platform = in_array(trim($input['platform'] ?? ''), ['pc', 'mobile'], true) ? trim($input['platform']) : 'pc';
        $pdo->prepare("INSERT INTO announcements (title, content, is_active, platform, created_at, updated_at) VALUES (:t, :c, 1, :p, :n, :n)")
            ->execute([':t' => $title, ':c' => $content, ':p' => $platform, ':n' => now()]);
        Response::success(['id' => $pdo->lastInsertId()], '公告已创建');
    } else {
        Response::error('METHOD_NOT_ALLOWED', '仅支持 GET/POST/PUT/DELETE', 405);
    }
} catch (Exception $e) {
    AppLogger::error('ANNOUNCEMENTS_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
