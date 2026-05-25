<?php
/**
 * @file api/admin/relation_jobs.php
 * @brief Admin API：查询 concept_relation_jobs（AI 关系生成任务列表）
 *
 * GET 参数：
 *   ?limit=20            最近多少条（默认 20，最大 100）
 *   ?status=running|success|failed  可选筛选
 *   ?source=xxx          可选精确匹配源概念
 *
 * 响应：{ jobs: [...], total: N }
 */

require_once __DIR__ . '/../bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/Database.php';

Permission::requireRole(['content_admin', 'super_admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET', 405);
    exit;
}

try {
    $pdo = Database::getInstance()->getPDO();

    $limit  = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 20;
    $status = in_array(($_GET['status'] ?? ''), ['running', 'success', 'failed', 'pending'], true) ? $_GET['status'] : '';
    $source = trim($_GET['source'] ?? '');

    $where = ['1=1'];
    $params = [];
    if ($status !== '') {
        $where[] = 'j.status = :st';
        $params[':st'] = $status;
    }
    if ($source !== '') {
        $where[] = 'j.target_keyword = :src';
        $params[':src'] = $source;
    }
    $whereSql = implode(' AND ', $where);

    // 总数
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM concept_relation_jobs j WHERE {$whereSql}");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    // 列表（带操作人昵称）
    $listStmt = $pdo->prepare("
        SELECT j.id,
               j.target_keyword AS source_keyword,
               j.status,
               j.error_message,
               j.relations_count,
               j.relations_saved,
               j.triggered_by,
               j.triggered_at,
               j.finished_at,
               u.username AS triggered_username,
               u.display_name AS triggered_display_name
        FROM concept_relation_jobs j
        LEFT JOIN users u ON u.id = j.triggered_by
        WHERE {$whereSql}
        ORDER BY j.id DESC
        LIMIT :lim
    ");
    foreach ($params as $k => $v) {
        $listStmt->bindValue($k, $v);
    }
    $listStmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $listStmt->execute();
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    // 计算运行时长（秒），前端展示
    foreach ($rows as &$r) {
        if (!empty($r['triggered_at']) && !empty($r['finished_at'])) {
            $r['duration_sec'] = max(0, strtotime($r['finished_at']) - strtotime($r['triggered_at']));
        } else {
            $r['duration_sec'] = null;
        }
    }
    unset($r);

    Response::success([
        'jobs'  => $rows,
        'total' => $total,
    ]);
} catch (Exception $e) {
    AppLogger::error('ADMIN_RELATION_JOBS_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '查询失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
