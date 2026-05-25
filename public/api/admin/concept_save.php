<?php
/**
 * @file api/admin/concept_save.php
 * @brief Admin API：保存概念（创建或更新）
 * @method POST
 *
 * POST Body (JSON)：
 * {
 *   "keyword": "商品",
 *   "base_explanation": "...",
 *   "deep_explanation": "...",
 *   "branches_json": "[...]",
 *   "status": "draft",
 *   "source": "manual",
 *   "aliases_json": "[...]",
 *   "tags_json": "[...]",
 *   "difficulty": "beginner"
 * }
 */

require_once __DIR__ . '/../bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/ConceptRepository.php';

Permission::requireRole(['content_admin', 'super_admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST', 405);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    Response::error('INVALID_REQUEST', '请求体必须是有效 JSON', 400);
    exit;
}

$keyword = trim($input['keyword'] ?? '');
if ($keyword === '') {
    Response::error('VALIDATION_FAILED', '概念名称不能为空', 400);
    exit;
}

$baseExplanation = trim($input['base_explanation'] ?? '');
if ($baseExplanation === '') {
    Response::error('VALIDATION_FAILED', '基础解释不能为空', 400);
    exit;
}

$validStatuses = ['draft', 'pending_review', 'published', 'archived', 'rejected'];
$status = $input['status'] ?? 'draft';
if (!in_array($status, $validStatuses)) {
    Response::error('VALIDATION_FAILED', '无效的状态值', 400);
    exit;
}

try {
    $repo = new ConceptRepository();
    $repo->save($keyword, [
        'base_explanation' => $baseExplanation,
        'deep_explanation' => trim($input['deep_explanation'] ?? '') ?: null,
        'branches_json' => $input['branches_json'] ?? '[]',
        'status' => $status,
        'source' => $input['source'] ?? 'manual',
        'aliases_json' => $input['aliases_json'] ?? null,
        'tags_json' => $input['tags_json'] ?? null,
        'difficulty' => $input['difficulty'] ?? null,
    ]);

    // 记录第一发现者（仅新建概念时，INSERT OR IGNORE 保证不可覆盖）
    if (!empty($input['is_new'])) {
        $pdo = Database::getInstance()->getPDO();
        $pdo->prepare("
            INSERT OR IGNORE INTO concept_discoveries (keyword, discoverer_id, discovered_at, trigger_keyword)
            VALUES (:k, :uid, :now, :tk)
        ")->execute([
            ':k' => $keyword,
            ':uid' => SessionManager::getUserId(),
            ':tk' => 'admin:' . $keyword,
            ':now' => app_now(),
        ]);
    }

    Response::success(['keyword' => $keyword], '概念保存成功');
} catch (Exception $e) {
    AppLogger::error('ADMIN_CONCEPT_SAVE_ERROR', ['message'=>$e->getMessage()]);
    Response::error('SERVER_ERROR', '保存失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
