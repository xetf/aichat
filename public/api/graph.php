<?php
/**
 * @file api/graph.php
 * @brief 公共接口：返回概念图谱数据（nodes + relations + types），供前端"概念图谱"视图使用。
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * @method GET
 * @param  ?min_confidence=0.5         置信度下限。默认从设置 content.graph_min_confidence 读。
 * @param  ?types=is_a,part_of,...     关系类型白名单（逗号分隔）。默认空 = 全部启用类型。
 * @param  ?keywords=a,b,c             只返回与这些 keyword 相关的关系。默认空 = 全部。
 * @param  ?include_isolated=0|1       是否包含没有任何关系的孤立概念。默认 0。
 *
 * @return JSON {
 *   "success": true,
 *   "data": {
 *     "nodes":     [{"keyword":"x","explanation":"..."}],
 *     "relations": [{"source":"a","target":"b","type":"is_a","confidence":0.9,"description":"..."}],
 *     "types":     [{"type_key":"is_a","label":"是一种","is_directed":1,"color":"#...","line_style":"solid"}],
 *     "stats":     {"node_count":N,"relation_count":M,"min_confidence":0.5}
 *   }
 * }
 *
 * 鉴权：与 concepts.php 一致——需要登录用户。
 */

require_once __DIR__ . '/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/classes/SessionManager.php';
SessionManager::start();
if (SessionManager::getUserId() === null) {
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/AuthService.php';
require_once __DIR__ . '/classes/ConceptRelationRepository.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET', 405);
    exit;
}

try {
    $repo = new ConceptRelationRepository();
    $pdo  = Database::getInstance()->getPDO();

    // ---- 解析参数 ----
    // 默认 min_confidence 来自系统设置（值类型为 string，需手工读取）
    $defaultMinConf = 0.5;
    $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = :k LIMIT 1");
    $stmt->execute([':k' => 'content.graph_min_confidence']);
    $rawSetting = $stmt->fetchColumn();
    if ($rawSetting !== false && is_numeric($rawSetting)) {
        $defaultMinConf = (float)$rawSetting;
    }
    $minConf = isset($_GET['min_confidence']) && is_numeric($_GET['min_confidence'])
        ? max(0.0, min(1.0, (float)$_GET['min_confidence']))
        : $defaultMinConf;

    $typesParam = trim($_GET['types'] ?? '');
    $typeFilter = [];
    if ($typesParam !== '') {
        $typeFilter = array_values(array_filter(array_map('trim', explode(',', $typesParam))));
    }

    $keywordsParam = trim($_GET['keywords'] ?? '');
    $keywordsFilter = [];
    if ($keywordsParam !== '') {
        $keywordsFilter = array_values(array_filter(array_map('trim', explode(',', $keywordsParam))));
    }

    $includeIsolated = isset($_GET['include_isolated']) && (string)$_GET['include_isolated'] === '1';

    // ---- 关系类型字典（启用项）----
    $allTypes = $repo->listTypes(true);
    $typesOut = array_map(function ($t) {
        return [
            'type_key'    => $t['type_key'],
            'label'       => $t['label'],
            'description' => $t['description'] ?? '',
            'is_directed' => (int)$t['is_directed'],
            'color'       => $t['color'],
            'line_style'  => $t['line_style'],
            'sort_order'  => (int)$t['sort_order'],
        ];
    }, $allTypes);

    // ---- 用户隔离（M5+）----
    // 默认仅显示当前用户探索过的概念之间的关系（与星图按 user 隔离的语义对齐，
    // 但通过独立开关 content.graph_show_all 控制，与 content.show_all_concepts 解耦）。
    $graphShowAll = AuthService::getSettingBool('content.graph_show_all', false);
    $keywordMode = 'either';
    $isolatedByUser = false;

    if (!$graphShowAll) {
        $userId = SessionManager::getUserId();
        // 数据源切换为 user_progress（与 concepts.php 一致）：保证清空浏览历史
        // 不会让用户的"已探索关系图"也被清空。user_progress 已按 (owner, keyword) 唯一。
        $stmt = $pdo->prepare(
            "SELECT keyword FROM user_progress
             WHERE user_id = :uid AND owner_type = 'user'"
        );
        $stmt->execute([':uid' => $userId]);
        $userKeywords = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'keyword');
        $isolatedByUser = true;

        if (empty($userKeywords)) {
            // 用户尚未探索任何概念 → 直接返回空
            Response::success([
                'nodes'     => [],
                'relations' => [],
                'types'     => $typesOut,
                'stats'     => [
                    'node_count'             => 0,
                    'relation_count'         => 0,
                    'min_confidence'         => $minConf,
                    'type_filter'            => $typeFilter,
                    'isolated'               => $includeIsolated,
                    'isolated_by_user'       => true,
                    'user_keyword_count'     => 0,
                    'relation_count_by_type' => [],
                ],
            ], '获取图谱数据成功');
            exit;
        }

        // 与外部 keywordsFilter 求交集（外部过滤优先级高，但只能在用户已探索的范围内）
        if (!empty($keywordsFilter)) {
            $keywordsFilter = array_values(array_intersect($keywordsFilter, $userKeywords));
        } else {
            $keywordsFilter = $userKeywords;
        }
        $keywordMode = 'both';   // 严格："两端都必须是用户探索过的"
    }

    // ---- 关系数据（应用全部过滤：confidence + types + 用户隔离）----
    $relations = $repo->getGraphRelations($minConf, $typeFilter, $keywordsFilter, $keywordMode);

    // ---- 按类型统计：保留 confidence + 用户隔离，但忽略 types 过滤 ----
    // 这样前端"绿/灰点"反映的是"当前范围内该类型是否还有可勾选的数据"，
    // 不会因用户当前勾选了哪些 types 而被误清零。
    if (!empty($typeFilter)) {
        // 用户传了 types 过滤 → 单独跑一次"忽略 types"的查询
        $relationsForCount = $repo->getGraphRelations($minConf, [], $keywordsFilter, $keywordMode);
    } else {
        // 没传 types 过滤时，复用 $relations 即可
        $relationsForCount = $relations;
    }
    $relationCountByType = [];
    foreach ($relationsForCount as $r) {
        $t = $r['relation_type'];
        $relationCountByType[$t] = ($relationCountByType[$t] ?? 0) + 1;
    }
    foreach ($typesOut as $t) {
        if (!isset($relationCountByType[$t['type_key']])) {
            $relationCountByType[$t['type_key']] = 0;
        }
    }

    // 聚合 keyword 集合（来自所有边两端）
    $relatedKeywords = [];
    foreach ($relations as $r) {
        $relatedKeywords[$r['source_keyword']] = true;
        $relatedKeywords[$r['target_keyword']] = true;
    }

    // ---- 节点查询 ----
    $nodes = [];
    if (!empty($relatedKeywords) || $includeIsolated) {
        // 决定要查哪些 keyword
        if ($includeIsolated) {
            // 全部已发布概念 + 关系两端
            $sql = "SELECT cn.keyword, cn.base_explanation
                    FROM concept_nodes cn
                    LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
                    WHERE COALESCE(cm.status, 'published') = 'published'
                    ORDER BY cn.id";
            $stmt = $pdo->query($sql);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $kws = array_keys($relatedKeywords);
            $ph = [];
            $params = [];
            foreach ($kws as $i => $kw) {
                $key = ':k' . $i;
                $ph[] = $key;
                $params[$key] = $kw;
            }
            $sql = "SELECT cn.keyword, cn.base_explanation
                    FROM concept_nodes cn
                    LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
                    WHERE cn.keyword IN (" . implode(',', $ph) . ")
                      AND COALESCE(cm.status, 'published') = 'published'";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        foreach ($rows as $row) {
            $nodes[] = [
                'keyword'     => $row['keyword'],
                'explanation' => $row['base_explanation'] ?: '',
            ];
        }
    }

    // ---- 统一 relations 字段命名（前端一致性）----
    $relationsOut = array_map(function ($r) {
        return [
            'source'      => $r['source_keyword'],
            'target'      => $r['target_keyword'],
            'type'        => $r['relation_type'],
            'confidence'  => (float)$r['confidence'],
            'description' => $r['description'] ?? '',
        ];
    }, $relations);

    Response::success([
        'nodes'     => $nodes,
        'relations' => $relationsOut,
        'types'     => $typesOut,
        'stats'     => [
            'node_count'             => count($nodes),
            'relation_count'         => count($relationsOut),
            'min_confidence'         => $minConf,
            'type_filter'            => $typeFilter,
            'isolated'               => $includeIsolated,
            'isolated_by_user'       => $isolatedByUser,
            'relation_count_by_type' => $relationCountByType,
        ],
    ], '获取图谱数据成功');

} catch (Exception $e) {
    AppLogger::error('GRAPH_API_FAILED', [
        'message' => $e->getMessage(),
        'trace'   => $e->getTraceAsString(),
    ]);
    Response::error('SERVER_ERROR', '获取图谱数据失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
