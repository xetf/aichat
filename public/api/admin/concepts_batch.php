<?php
/**
 * @file concepts_batch.php
 * @brief Admin API：概念批量操作（删除 / 改状态）
 * @method POST  {action, keywords[], target_status?}
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/SessionManager.php';
require_once __DIR__ . '/../classes/Database.php';

Permission::requireRole(['content_admin', 'super_admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST', 405);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $input['action'] ?? '';
$keywords = $input['keywords'] ?? [];
$targetStatus = $input['target_status'] ?? '';

if (!is_array($keywords) || empty($keywords)) {
    Response::error('INVALID_REQUEST', '请选择至少一个概念', 400);
    exit;
}

if (!in_array($action, ['delete', 'change_status'])) {
    Response::error('INVALID_REQUEST', '不支持的操作: ' . $action, 400);
    exit;
}
if ($action === 'change_status' && !in_array($targetStatus, ['draft', 'published', 'archived', 'rejected', 'pending_review'])) {
    Response::error('INVALID_REQUEST', '无效的目标状态', 400);
    exit;
}

$pdo = Database::getInstance()->getPDO();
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

        if ($action === 'delete') {
            // 级联清理顺序：discoveries → metadata → relations(两端) → user_history → concept_nodes 主表
            // 说明：user_notes / learning_progress 属用户私有数据，故意保留；后续若同名概念被重新生成可恢复笔记
            $pdo->prepare("DELETE FROM concept_discoveries WHERE keyword = :k")->execute([':k' => $kw]);
            $pdo->prepare("DELETE FROM concept_metadata WHERE keyword = :k")->execute([':k' => $kw]);
            $pdo->prepare("DELETE FROM concept_relations WHERE source_keyword = :k OR target_keyword = :k")->execute([':k' => $kw]);
            $pdo->prepare("DELETE FROM user_history WHERE keyword = :k")->execute([':k' => $kw]);
            $stmt = $pdo->prepare("DELETE FROM concept_nodes WHERE keyword = :k");
            $stmt->execute([':k' => $kw]);
        } else {
            $now = app_now();
            $stmt = $pdo->prepare("
                INSERT INTO concept_metadata (keyword, status, source, updated_at)
                VALUES (:k, :s, 'manual', :now)
                ON CONFLICT(keyword) DO UPDATE SET status = :s2, updated_at = :now2
            ");
            $stmt->execute([':k' => $kw, ':s' => $targetStatus, ':s2' => $targetStatus, ':now' => $now, ':now2' => $now]);
        }

        if ($stmt->rowCount() > 0 || $action === 'change_status') {
            $done++;
        } else {
            $failed[] = ['keyword' => $kw, 'reason' => '不存在'];
        }
    }

    $pdo->commit();

    AppLogger::info('CONCEPT_BATCH_' . strtoupper($action), [
        'operator' => SessionManager::getUserId(),
        'count'    => $done,
        'keywords' => $keywords,
    ]);

    Response::success([
        'done'   => $done,
        'failed' => $failed,
    ], "批量操作完成，成功 {$done} 个" . (count($failed) ? '，失败 ' . count($failed) . ' 个' : ''));
} catch (Exception $e) {
    $pdo->rollBack();
    AppLogger::error('CONCEPT_BATCH_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '批量操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
