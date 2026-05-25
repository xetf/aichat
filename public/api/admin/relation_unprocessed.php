<?php
/**
 * @file api/admin/relation_unprocessed.php
 * @brief Admin API：列出"还没成功跑过 AI 关系生成"的概念 keyword（M5 · 一键全库批量分析支撑）
 *
 * 判别"已分析"的依据：concept_relation_jobs 表存在 status='success' 且 target_keyword=该概念 的记录。
 *
 * GET Query：
 *   ?include_failed=0|1   是否把"只有 failed 记录、从未成功"的概念也算"未分析"。默认 1。
 *
 * 响应：
 *   Response::success({
 *     "total": N,                      // concept_nodes 已发布概念总数
 *     "unprocessed_count": M,
 *     "keywords": ["xxx", "yyy", ...]  // 未分析过的 keyword 列表（按 cn.id DESC）
 *   })
 *
 * 仅 content_admin / super_admin 可调用。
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

    // 总数：所有已发布概念
    $totalStmt = $pdo->query("
        SELECT COUNT(*) FROM concept_nodes cn
        LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
        WHERE COALESCE(cm.status, 'published') = 'published'
    ");
    $total = (int)$totalStmt->fetchColumn();

    // 未分析过的 keyword 列表：与 RelationGenerationService::pickBatchSources('never') 一致逻辑，
    // 但不限 limit。
    $sql = "
        SELECT cn.keyword
        FROM concept_nodes cn
        LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
        LEFT JOIN (
            SELECT target_keyword, MAX(finished_at) AS last_success
            FROM concept_relation_jobs
            WHERE status = 'success'
            GROUP BY target_keyword
        ) j ON j.target_keyword = cn.keyword
        WHERE COALESCE(cm.status, 'published') = 'published'
          AND j.last_success IS NULL
        ORDER BY cn.id DESC
    ";
    $stmt = $pdo->query($sql);
    $keywords = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'keyword');

    Response::success([
        'total'             => $total,
        'unprocessed_count' => count($keywords),
        'keywords'          => $keywords,
    ], '获取未分析概念列表成功');
} catch (Exception $e) {
    AppLogger::error('RELATION_UNPROCESSED_ERROR', [
        'message' => $e->getMessage(),
        'trace'   => $e->getTraceAsString(),
    ]);
    Response::error(
        'SERVER_ERROR',
        '获取未分析概念列表失败',
        500,
        AppConfig::isDebug() ? $e->getMessage() : null
    );
}
