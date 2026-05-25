<?php
/**
 * @file search.php
 * @brief 全文搜索接口。支持概念名称、释义内容的模糊匹配搜索
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * @method GET
 * @param q - 搜索关键词（最少2个字符）
 * @param limit - 返回结果数量限制（默认20，最大50）
 * @return JSON {"success":true,"data":{"q":"...","total":N,"results":[...]}}
 */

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

require_once __DIR__ . '/classes/Database.php';

// 参数获取与校验
$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$limit = isset($_GET['limit']) ? min(max((int)$_GET['limit'], 1), 50) : 20;

if (strlen($q) < 2) {
    Response::error('INVALID_PARAM', '搜索关键词至少需要2个字符', 400);
    return;
}

try {
    $db = Database::getInstance();
    $pdo = $db->getPDO();

    // 使用 LIKE 进行模糊搜索，覆盖 keyword、base_explanation、deep_explanation 字段
    // SQLite 的 LIKE 默认不区分大小写（对ASCII字符），对中文也是逐字匹配
    $likeParam = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';

    $stmt = $pdo->prepare(
        'SELECT keyword, base_explanation, deep_explanation 
         FROM concept_nodes 
         WHERE keyword LIKE :q1 
            OR base_explanation LIKE :q2 
            OR deep_explanation LIKE :q3
         ORDER BY 
            CASE WHEN keyword LIKE :q4 THEN 1 ELSE 2 END,
            keyword
         LIMIT :limit'
    );

    $stmt->bindValue(':q1', $likeParam, PDO::PARAM_STR);
    $stmt->bindValue(':q2', $likeParam, PDO::PARAM_STR);
    $stmt->bindValue(':q3', $likeParam, PDO::PARAM_STR);
    $stmt->bindValue(':q4', $q . '%', PDO::PARAM_STR);  // 前缀匹配优先
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 构建结果集：提取匹配的高亮上下文
    $results = [];
    foreach ($rows as $row) {
        $matchedFields = [];
        $highlightSnippet = null;

        // 安全检查字段是否存在且非空
        $keywordVal = isset($row['keyword']) ? (string)$row['keyword'] : '';
        $baseVal = isset($row['base_explanation']) ? (string)$row['base_explanation'] : '';
        $deepVal = isset($row['deep_explanation']) ? (string)$row['deep_explanation'] : '';

        // 检查哪些字段匹配（使用 stripos，兼容无 mbstring 扩展环境）
        // SQLite 的 LIKE 已完成过滤，此处仅用于判断匹配类型和提取摘要
        $keywordMatch = ($keywordVal !== '' && stripos($keywordVal, $q) !== false);
        $baseMatch = ($baseVal !== '' && stripos($baseVal, $q) !== false);
        $deepMatch = ($deepVal !== '' && stripos($deepVal, $q) !== false);

        if ($keywordMatch) $matchedFields[] = 'keyword';
        if ($baseMatch) $matchedFields[] = 'content';
        if ($deepMatch) $matchedFields[] = 'deep_content';

        // 提取摘要文本（优先从 base_explanation 取上下文）
        $snippetText = '';
        if ($baseMatch && $baseVal !== '') {
            $snippetText = extractSnippet($baseVal, $q);
        } elseif ($deepMatch && $deepVal !== '') {
            $snippetText = extractSnippet($deepVal, $q);
        }

        $results[] = [
            'keyword'          => $keywordVal,
            'base_explanation' => substr($baseVal, 0, 100),
            'matched_fields'   => $matchedFields,
            'snippet'          => $snippetText
        ];
    }

    // 同时返回总数（用于前端显示"共 N 条结果"）
    $countStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM concept_nodes 
         WHERE keyword LIKE :q1 OR base_explanation LIKE :q2 OR deep_explanation LIKE :q3'
    );
    $countStmt->bindValue(':q1', $likeParam, PDO::PARAM_STR);
    $countStmt->bindValue(':q2', $likeParam, PDO::PARAM_STR);
    $countStmt->bindValue(':q3', $likeParam, PDO::PARAM_STR);
    $countStmt->execute();
    $totalCount = (int)$countStmt->fetchColumn();

    Response::success([
        'q'       => $q,
        'total'   => $totalCount,
        'limit'   => $limit,
        'results' => $results
    ], '搜索完成');

} catch (Exception $e) {
    AppLogger::error('SEARCH_FAILED', ['q' => $q, 'message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '搜索失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

/**
 * 从文本中提取包含关键词的上下文片段
 *
 * @param string $text 原始文本
 * @param string $keyword 搜索关键词
 * @param int $contextLength 上下文字符数（关键词两侧各取这么多）
 * @return string 高亮片段
 */
function extractSnippet($text, $keyword, $contextLength = 30)
{
    if ($text === '' || $text === null) return '';
    $pos = stripos($text, $keyword);
    if ($pos === false) return '';

    $start = max(0, $pos - $contextLength);
    $end = min(strlen($text), $pos + strlen($keyword) + $contextLength);

    $snippet = substr($text, $start, $end - $start);

    // 添加省略号
    $prefix = $start > 0 ? '...' : '';
    $suffix = $end < strlen($text) ? '...' : '';

    return $prefix . trim($snippet) . $suffix;
}
