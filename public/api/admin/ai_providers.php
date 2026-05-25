<?php
/**
 * @file ai_providers.php
 * @brief Admin API：AI 提供商配置管理（CRUD + 连通性测试）
 * @method GET          列出所有提供商
 * @method POST         新增提供商
 * @method POST ?action=test  连通性测试
 * @method PUT          更新提供商
 * @method DELETE ?id=1 删除提供商
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/SessionManager.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/AIProviderService.php';

Permission::requireSuperAdmin();
$svc = new AIProviderService(Database::getInstance()->getPDO());

try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        Response::success(['providers' => $svc->listAll()]);
    } elseif ($method === 'DELETE') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) { Response::error('INVALID_REQUEST', '缺少 id', 400); exit; }
        $svc->delete($id);
        AppLogger::info('AI_PROVIDER_DELETED', ['operator' => SessionManager::getUserId(), 'id' => $id]);
        Response::success(null, '提供商已删除');
    } elseif ($method === 'PUT') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $svc->save($input, 'update');
        AppLogger::info('AI_PROVIDER_UPDATED', ['operator' => SessionManager::getUserId()]);
        Response::success(null, '提供商更新成功');
    } elseif ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $action = $_GET['action'] ?? '';
        if ($action === 'test') {
            Response::success($svc->testConnectivity($input));
        } elseif ($action === 'set-default') {
            $svc->setDefault((int)($input['id'] ?? 0));
            AppLogger::info('AI_PROVIDER_SET_DEFAULT', ['operator' => SessionManager::getUserId(), 'id' => $input['id'] ?? 0]);
            Response::success(null, '已设为默认提供商');
        } else {
            $svc->save($input, 'create');
            AppLogger::info('AI_PROVIDER_CREATED', ['operator' => SessionManager::getUserId()]);
            Response::success(null, '提供商创建成功');
        }
    } else {
        Response::error('METHOD_NOT_ALLOWED', '仅支持 GET/POST/PUT/DELETE', 405);
    }
} catch (InvalidArgumentException $e) {
    Response::error('INVALID_REQUEST', $e->getMessage(), 400);
} catch (Exception $e) {
    AppLogger::error('AI_PROVIDER_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
