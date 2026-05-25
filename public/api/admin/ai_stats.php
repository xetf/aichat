<?php
/**
 * @file ai_stats.php
 * @brief Admin API：AI 调用统计数据（供数据仪表盘使用）
 * @method GET    全站 AI 调用统计 + 按用户统计
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/AILedgerService.php';

Permission::requireRole(['content_admin', 'super_admin']);

$ledger = new AILedgerService(Database::getInstance()->getPDO());

try {
    $stats = $ledger->getStats();

    // 额外：概念来源分布（饼图用）
    $pdo = Database::getInstance()->getPDO();
    $sourceDist = $pdo->query("
        SELECT COALESCE(cm.source, 'unknown') AS source, COUNT(*) AS cnt
        FROM concept_nodes cn
        LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
        GROUP BY cm.source
    ")->fetchAll(PDO::FETCH_KEY_PAIR);

    // 在线用户数
    $twoMinAgo = date('Y-m-d H:i:s', time() - 120);
    $onlineStmt = $pdo->prepare("
        SELECT COUNT(*) FROM users
        WHERE last_heartbeat_at >= :twoMinAgo
    ");
    $onlineStmt->execute([':twoMinAgo' => $twoMinAgo]);
    $onlineCount = (int)$onlineStmt->fetchColumn();

    // 用户总数
    $userTotal = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

    // 词条总数
    $conceptTotal = (int)$pdo->query("SELECT COUNT(*) FROM concept_nodes")->fetchColumn();

    // 最近生成词条
    $recentConcepts = $pdo->query("
        SELECT cd.keyword, cd.discoverer_id, cd.discovered_at, cd.trigger_keyword,
               u.display_name AS discoverer_name
        FROM concept_discoveries cd
        LEFT JOIN users u ON cd.discoverer_id = u.id
        ORDER BY cd.discovered_at DESC LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    Response::success([
        'ai_stats'        => $stats,
        'source_dist'     => $sourceDist ?: [],
        'online_count'    => $onlineCount,
        'user_total'      => $userTotal,
        'concept_total'   => $conceptTotal,
        'recent_concepts' => $recentConcepts ?: [],
    ]);
} catch (Exception $e) {
    AppLogger::error('AI_STATS_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '获取统计数据失败', 500);
}
