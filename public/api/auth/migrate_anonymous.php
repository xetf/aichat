<?php
/**
 * @file migrate_anonymous.php
 * @brief Auth API：手动触发匿名数据迁移
 * @method POST
 *
 * 请求体（JSON）：
 * { "client_id": "mksx_xxx" }
 *
 * 用途：登录时迁移失败或用户手动触发重新同步
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST 请求', 405);
    exit;
}

require_once __DIR__ . '/../classes/SessionManager.php';
require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/AnonymousDataMigrationService.php';

// 必须已登录
Permission::requireLogin();

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

if (!is_array($input)) {
    Response::error('INVALID_REQUEST', '请求体必须是有效的 JSON 格式', 400);
    exit;
}

$clientId = trim($input['client_id'] ?? '');

if ($clientId === '') {
    Response::error('VALIDATION_FAILED', 'client_id 不能为空', 400);
    exit;
}

try {
    $userId = SessionManager::getUserId();
    $db = Database::getInstance();
    $service = new AnonymousDataMigrationService($db->getPDO());

    $result = $service->migrate($userId, $clientId);

    if ($result['migrated']) {
        Response::success([
            'total'   => $result['total'],
            'details' => $result['details'],
        ], "数据同步成功，共迁移 {$result['total']} 条记录");
    } else {
        Response::success(null, $result['reason'] === 'already_linked' ? '该设备数据已关联，无需重复迁移' : '没有需要迁移的数据');
    }
} catch (Exception $e) {
    AppLogger::error('MIGRATE_ANONYMOUS_ERROR', [
        'message' => $e->getMessage(),
    ]);
    Response::error('SERVER_ERROR', '数据迁移失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
