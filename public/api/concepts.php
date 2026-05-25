<?php
/**
 * @file concepts.php
 * @brief 接口4：获取所有已入库的概念列表（用于前端初始化星空节点）
 * @author Marx-Nexus Team
 * @version 2.0.0
 *
 * @method GET
 * @return JSON {"success":true,"data":{"count":N,"concepts":[...]},"message":"ok","error":null}
 */

// 加载 bootstrap（统一初始化入口）
require_once __DIR__ . '/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// 登录鉴权
require_once __DIR__ . '/classes/SessionManager.php';
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

// 加载业务依赖
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/AuthService.php';

try {
    $db = Database::getInstance();
    $pdo = $db->getPDO();
    $userId = SessionManager::getUserId();

    // 检查是否展示全库概念（后台开关），默认仅展示本用户探索过的
    $showAll = AuthService::getSettingBool('content.show_all_concepts', false);

    if ($showAll) {
        $stmt = $pdo->prepare(
            "SELECT cn.keyword, cn.base_explanation, cn.branches_json, cn.deep_explanation
             FROM concept_nodes cn
             LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
             WHERE COALESCE(cm.status, 'published') = 'published'
             ORDER BY cn.id"
        );
        $stmt->execute();
    } else {
        // 数据源切换为 user_progress（持久"已学概念事实表"），与浏览历史清空操作解耦
        $stmt = $pdo->prepare(
            "SELECT cn.keyword, cn.base_explanation, cn.branches_json, cn.deep_explanation
             FROM concept_nodes cn
             LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
             INNER JOIN user_progress up ON cn.keyword = up.keyword
             WHERE COALESCE(cm.status, 'published') = 'published'
               AND up.user_id = :uid AND up.owner_type = 'user'
             ORDER BY cn.id"
        );
        $stmt->execute([':uid' => $userId]);
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 将branches_json从JSON字符串转为对象数组
    $concepts = [];
    foreach ($rows as $row) {
        $conceptData = [
            'keyword'          => $row['keyword'],
            'base_explanation' => $row['base_explanation'] ?: '',
            'deep_explanation' => $row['deep_explanation'] ?? null,
            'branches'         => []
        ];

        if (!empty($row['branches_json'])) {
            $branches = json_decode($row['branches_json'], true);
            if (is_array($branches)) {
                $conceptData['branches'] = $branches;
            }
        }

        $concepts[] = $conceptData;
    }

    Response::success([
        'count'    => count($concepts),
        'concepts' => $concepts
    ], '获取概念列表成功');

} catch (Exception $e) {
    AppLogger::error('CONCEPTS_LIST_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '获取概念列表失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
