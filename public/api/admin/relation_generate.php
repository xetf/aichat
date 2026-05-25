<?php
/**
 * @file api/admin/relation_generate.php
 * @brief Admin API：对单个源概念触发 AI 语义关系生成（M2 · 单点）
 *
 * POST Body（JSON）：
 *   {
 *     "source_keyword": "商品",             // 必填
 *     "candidate_keywords": ["货币", ...],  // 可选；不传则自动挑最近 N 个已发布概念
 *     "candidate_limit": 20,                // 可选，自动候选上限，默认 20
 *     "max_per_source": 10                  // 可选，AI 返回条数上限（覆盖 settings 默认值）
 *   }
 *
 * 响应：Response::success 含 job_id / saved / preview / rejected 等
 *
 * 仅 content_admin / super_admin 可调用。
 */

require_once __DIR__ . '/../bootstrap.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/AuthService.php';
require_once __DIR__ . '/../classes/RelationGenerationService.php';

Permission::requireRole(['content_admin', 'super_admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST', 405);
    exit;
}

// AI 调用单次最长 5 分钟（DeepSeek 等慢模型），脚本时限再留 30s 余量
@set_time_limit(330);

try {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        Response::error('INVALID_REQUEST', '请求体必须是 JSON', 400);
        exit;
    }

    $source = trim($input['source_keyword'] ?? '');
    if ($source === '') {
        Response::error('VALIDATION_FAILED', 'source_keyword 不能为空', 400);
        exit;
    }

    $operatorId  = SessionManager::getUserId();
    $service     = new RelationGenerationService();

    // 决定 max_per_source（优先用入参，否则读设置）
    $maxPer = isset($input['max_per_source']) && (int)$input['max_per_source'] > 0
        ? min(30, (int)$input['max_per_source'])
        : AuthService::getSettingInt('content.graph_max_relations_per_concept', 10);

    // 决定候选列表
    if (!empty($input['candidate_keywords']) && is_array($input['candidate_keywords'])) {
        $candidates = array_map('strval', $input['candidate_keywords']);
    } else {
        $candidateLimit = isset($input['candidate_limit']) && (int)$input['candidate_limit'] > 0
            ? min(50, (int)$input['candidate_limit'])
            : 20;
        $candidates = $service->pickAutoCandidates($source, $candidateLimit);
    }

    if (empty($candidates)) {
        Response::error('NO_CANDIDATES', '没有可用的候选概念（候选为空或全部被过滤）', 400);
        exit;
    }

    $result = $service->generateForSource($source, $candidates, $maxPer, $operatorId);

    if ($result['status'] === 'failed') {
        Response::error(
            'RELATION_GEN_FAILED',
            $result['error'] ?? '关系生成失败',
            502,
            ['job_id' => $result['job_id']]
        );
        exit;
    }

    Response::success(
        $result,
        "已为「{$source}」生成 {$result['saved']} 条关系（AI 返回 {$result['ai_returned']} 条）"
    );
} catch (Exception $e) {
    AppLogger::error('RELATION_GEN_ERROR', [
        'message' => $e->getMessage(),
        'trace'   => $e->getTraceAsString(),
    ]);
    Response::error('SERVER_ERROR', '关系生成失败，请查看日志', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
