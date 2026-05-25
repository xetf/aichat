<?php
/**
 * @file api/admin/relations.php
 * @brief Admin API：概念关系审核 / 编辑（M3）
 *
 * GET    ?status=&relation_type=&source=&keyword=&search=&page=&limit=
 *           ↳ 分页列表，附带状态分布 counts
 *
 * POST   {"action":"approve","ids":[1,2,3]}            批量通过 → status=published
 * POST   {"action":"reject", "ids":[1,2,3]}            批量驳回 → status=rejected
 * POST   {"action":"delete", "ids":[1,2,3]}            批量物理删除
 * POST   {"action":"update", "id":1, "fields":{...}}   单条编辑 (relation_type/description/confidence/status)
 * POST   {"action":"create", "fields":{...}}           人工新建关系（source 强制 manual，状态 published）
 *
 * 仅 content_admin / super_admin 可调用。
 */

require_once __DIR__ . '/../bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/ConceptRelationRepository.php';

Permission::requireRole(['content_admin', 'super_admin']);

$repo       = new ConceptRelationRepository();
$operatorId = SessionManager::getUserId();
$method     = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        handleList($repo);
    } elseif ($method === 'POST') {
        handlePost($repo, $operatorId);
    } else {
        Response::error('METHOD_NOT_ALLOWED', '仅支持 GET/POST', 405);
    }
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (RuntimeException $e) {
    Response::error('OPERATION_FAILED', $e->getMessage(), 409);
} catch (Exception $e) {
    AppLogger::error('ADMIN_RELATIONS_ERROR', [
        'message' => $e->getMessage(),
        'trace'   => $e->getTraceAsString(),
    ]);
    Response::error('SERVER_ERROR', '请求失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

// ============================================================
// 处理函数
// ============================================================

/**
 * GET：分页列表 + 状态计数
 */
function handleList(ConceptRelationRepository $repo): void
{
    $filters = [];
    if (!empty($_GET['status']))         $filters['status']         = $_GET['status'];
    if (!empty($_GET['relation_type']))  $filters['relation_type']  = $_GET['relation_type'];
    if (!empty($_GET['source']))         $filters['source']         = $_GET['source'];
    if (!empty($_GET['source_keyword'])) $filters['source_keyword'] = trim($_GET['source_keyword']);
    if (!empty($_GET['target_keyword'])) $filters['target_keyword'] = trim($_GET['target_keyword']);
    if (!empty($_GET['keyword']))        $filters['keyword']        = trim($_GET['keyword']);
    if (!empty($_GET['search']))         $filters['search']         = trim($_GET['search']);

    $page  = max(1, (int)($_GET['page'] ?? 1));
    $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));

    $result = $repo->listRelations($filters, $page, $limit);
    $counts = $repo->countByStatus();

    Response::success([
        'relations' => $result['relations'],
        'total'     => $result['total'],
        'page'      => $result['page'],
        'limit'     => $result['limit'],
        'counts'    => $counts,
        'filters'   => $filters,
    ]);
}

/**
 * POST：根据 action 路由
 */
function handlePost(ConceptRelationRepository $repo, ?int $operatorId): void
{
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        Response::error('INVALID_REQUEST', '请求体必须是 JSON', 400);
        return;
    }

    $action = trim($input['action'] ?? '');
    if ($action === '') {
        Response::error('VALIDATION_FAILED', 'action 不能为空', 400);
        return;
    }

    switch ($action) {
        case 'approve':
            actionBatchStatus($repo, $input, ConceptRelationRepository::STATUS_PUBLISHED, $operatorId, '已通过');
            return;

        case 'reject':
            actionBatchStatus($repo, $input, ConceptRelationRepository::STATUS_REJECTED, $operatorId, '已驳回');
            return;

        case 'delete':
            $ids = sanitizeIds($input['ids'] ?? []);
            if (empty($ids)) {
                Response::error('VALIDATION_FAILED', 'ids 不能为空', 400);
                return;
            }
            $n = $repo->batchDelete($ids);
            AppLogger::info('ADMIN_RELATIONS_DELETE', ['count' => $n, 'ids' => $ids, 'op' => $operatorId]);
            Response::success(['deleted' => $n], "已删除 {$n} 条");
            return;

        case 'update':
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0) {
                Response::error('VALIDATION_FAILED', 'id 无效', 400);
                return;
            }
            $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
            $allowed = array_intersect_key($fields, array_flip(['relation_type', 'description', 'confidence', 'status']));
            if (empty($allowed)) {
                Response::error('VALIDATION_FAILED', '没有可修改的字段', 400);
                return;
            }
            $repo->updateFields($id, $allowed, $operatorId);
            AppLogger::info('ADMIN_RELATIONS_UPDATE', ['id' => $id, 'fields' => $allowed, 'op' => $operatorId]);
            $row = $repo->getById($id);
            Response::success(['relation' => $row], '已更新');
            return;

        case 'create':
            actionCreate($repo, $input, $operatorId);
            return;

        default:
            Response::error('VALIDATION_FAILED', "未知 action: {$action}", 400);
    }
}

/**
 * 批量状态变更（approve / reject）
 */
function actionBatchStatus(
    ConceptRelationRepository $repo,
    array $input,
    string $targetStatus,
    ?int $operatorId,
    string $okWord
): void {
    $ids = sanitizeIds($input['ids'] ?? []);
    if (empty($ids)) {
        Response::error('VALIDATION_FAILED', 'ids 不能为空', 400);
        return;
    }
    $n = $repo->batchUpdateStatus($ids, $targetStatus, $operatorId);
    AppLogger::info('ADMIN_RELATIONS_STATUS', [
        'status' => $targetStatus, 'count' => $n, 'ids' => $ids, 'op' => $operatorId
    ]);
    Response::success(['updated' => $n, 'status' => $targetStatus], "{$okWord} {$n} 条");
}

/**
 * 人工新建一条关系：source=manual，status=published
 */
function actionCreate(ConceptRelationRepository $repo, array $input, ?int $operatorId): void
{
    $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
    $sk  = trim($fields['source_keyword'] ?? '');
    $tk  = trim($fields['target_keyword'] ?? '');
    $rt  = trim($fields['relation_type'] ?? '');
    $desc = isset($fields['description']) ? trim((string)$fields['description']) : null;
    $conf = isset($fields['confidence']) ? max(0.0, min(1.0, (float)$fields['confidence'])) : 1.0;

    if ($sk === '' || $tk === '' || $rt === '') {
        Response::error('VALIDATION_FAILED', 'source_keyword / target_keyword / relation_type 必填', 400);
        return;
    }
    if ($sk === $tk) {
        Response::error('VALIDATION_FAILED', '不能创建自环关系（source = target）', 400);
        return;
    }

    // 校验两端 keyword 真实存在
    $pdo = Database::getInstance()->getPDO();
    $stmt = $pdo->prepare("SELECT keyword FROM concept_nodes WHERE keyword IN (:a, :b)");
    $stmt->execute([':a' => $sk, ':b' => $tk]);
    $found = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'keyword');
    if (!in_array($sk, $found, true)) {
        Response::error('VALIDATION_FAILED', "源概念「{$sk}」不存在", 400);
        return;
    }
    if (!in_array($tk, $found, true)) {
        Response::error('VALIDATION_FAILED', "目标概念「{$tk}」不存在", 400);
        return;
    }

    $id = $repo->upsert($sk, $tk, $rt, [
        'description' => $desc,
        'confidence'  => $conf,
        'source'      => ConceptRelationRepository::SOURCE_MANUAL,
        'status'      => ConceptRelationRepository::STATUS_PUBLISHED,
        'created_by'  => $operatorId,
    ]);
    $row = $repo->getById($id);
    AppLogger::info('ADMIN_RELATIONS_CREATE', ['id' => $id, 's' => $sk, 't' => $tk, 'type' => $rt, 'op' => $operatorId]);
    Response::success(['relation' => $row, 'id' => $id], '已创建');
}

/**
 * 把 ids 输入清洗成正整数数组
 *
 * @return int[]
 */
function sanitizeIds($input): array
{
    if (!is_array($input)) return [];
    $out = [];
    foreach ($input as $v) {
        $iv = (int)$v;
        if ($iv > 0) $out[] = $iv;
    }
    return array_values(array_unique($out));
}
