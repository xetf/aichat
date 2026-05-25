<?php
/**
 * @file api/admin/relation_types.php
 * @brief Admin API：关系类型字典 CRUD
 *
 * @method GET  /api/admin/relation_types.php                返回所有类型
 * @method POST /api/admin/relation_types.php  action=save   新建或更新（UPSERT）
 * @method POST /api/admin/relation_types.php  action=delete 删除（被引用时会拒绝）
 * @method POST /api/admin/relation_types.php  action=toggle 切换 enabled 状态
 *
 * 仅 content_admin / super_admin 可访问
 */

require_once __DIR__ . '/../bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/ConceptRelationRepository.php';

Permission::requireRole(['content_admin', 'super_admin']);

$repo = new ConceptRelationRepository();

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $types = $repo->listTypes(false);
        Response::success(['types' => $types, 'total' => count($types)]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        Response::error('METHOD_NOT_ALLOWED', '仅支持 GET / POST', 405);
        exit;
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        Response::error('INVALID_REQUEST', '请求体必须是 JSON', 400);
        exit;
    }

    $action = $input['action'] ?? '';

    switch ($action) {
        case 'save':
            handleSave($repo, $input);
            break;
        case 'delete':
            handleDelete($repo, $input);
            break;
        case 'toggle':
            handleToggle($repo, $input);
            break;
        default:
            Response::error('INVALID_ACTION', "未知的 action: {$action}", 400);
    }
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (RuntimeException $e) {
    // 业务规则错误（如删除被引用的类型）
    Response::error('BUSINESS_RULE_VIOLATION', $e->getMessage(), 409);
} catch (Exception $e) {
    AppLogger::error('ADMIN_RELATION_TYPES_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

// ============================================================

function handleSave(ConceptRelationRepository $repo, array $input): void
{
    $typeKey = trim($input['type_key'] ?? '');
    if ($typeKey === '') {
        Response::error('VALIDATION_FAILED', 'type_key 不能为空', 400);
        exit;
    }

    $repo->saveType($typeKey, [
        'label'       => trim($input['label'] ?? ''),
        'description' => trim($input['description'] ?? '') ?: null,
        'is_directed' => !empty($input['is_directed']),
        'color'       => trim($input['color'] ?? '#999999'),
        'line_style'  => $input['line_style'] ?? 'solid',
        'sort_order'  => (int)($input['sort_order'] ?? 0),
        'enabled'     => !empty($input['enabled']),
    ]);

    Response::success(['type_key' => $typeKey], '已保存');
}

function handleDelete(ConceptRelationRepository $repo, array $input): void
{
    $typeKey = trim($input['type_key'] ?? '');
    if ($typeKey === '') {
        Response::error('VALIDATION_FAILED', 'type_key 不能为空', 400);
        exit;
    }
    $repo->deleteType($typeKey);
    Response::success(['type_key' => $typeKey], '已删除');
}

function handleToggle(ConceptRelationRepository $repo, array $input): void
{
    $typeKey = trim($input['type_key'] ?? '');
    if ($typeKey === '') {
        Response::error('VALIDATION_FAILED', 'type_key 不能为空', 400);
        exit;
    }
    $existing = $repo->getType($typeKey);
    if ($existing === null) {
        Response::error('NOT_FOUND', '关系类型不存在', 404);
        exit;
    }

    $newEnabled = !((int)$existing['enabled'] === 1);
    $repo->saveType($typeKey, [
        'label'       => $existing['label'],
        'description' => $existing['description'],
        'is_directed' => (int)$existing['is_directed'] === 1,
        'color'       => $existing['color'],
        'line_style'  => $existing['line_style'],
        'sort_order'  => (int)$existing['sort_order'],
        'enabled'     => $newEnabled,
    ]);

    Response::success(['type_key' => $typeKey, 'enabled' => $newEnabled], $newEnabled ? '已启用' : '已禁用');
}
