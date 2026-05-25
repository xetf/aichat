<?php
/**
 * @file progress.php
 * @brief 学习进度 API。基于浏览历史聚合统计用户学习情况
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * GET /api/progress.php → 获取当前用户的学习进度概览（概念数、浏览次数、最近学习等）
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/HistoryRepository.php';
require_once __DIR__ . '/classes/SessionManager.php';
require_once __DIR__ . '/classes/RequestContext.php';

// 登录鉴权
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: X-Client-Id');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    $db = Database::getInstance();
    $pdo = $db->getPDO();
    $historyRepo = new HistoryRepository($pdo);

    // 确定当前身份
    $currentUser = SessionManager::getCurrentUser();
    if ($currentUser && isset($currentUser['id'])) {
        $ownerId = (string)$currentUser['id'];
        $ownerType = 'user';
    } else {
        $ownerId = RequestContext::getClientId();
        $ownerType = 'anonymous';
    }

    // 1. 已学概念数（去重）
    $uniqueConcepts = $historyRepo->getProgressStats($ownerId, $ownerType);

    // 2. 总浏览次数
    $totalViews = $historyRepo->getTotalViewCount($ownerId, $ownerType);

    // 3. 最近学习的概念（去重，按最新查看时间排序，最多10个）
    $recentConcepts = $historyRepo->listRecentUnique($ownerId, $ownerType, 10);

    // 4. 最近7天每天的学习活跃度
    $weeklyActivity = $historyRepo->getWeeklyActivity($ownerId, $ownerType);

    Response::success([
        'total_concepts'   => (int)$uniqueConcepts,
        'total_views'      => (int)$totalViews,
        'recent_concepts'  => $recentConcepts,
        'weekly_activity' => $weeklyActivity,
        'owner_type'       => $ownerType
    ], '获取学习进度成功');

} catch (Exception $e) {
    AppLogger::error('PROGRESS_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '获取学习进度失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
