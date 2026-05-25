<?php
/**
 * @file api/admin/relation_generate_batch.php
 * @brief Admin API：批量对多个源概念触发 AI 语义关系生成（M2 · 批量）
 *
 * 采用「同步批处理」模式：一次请求处理 N 个概念（默认 5，最大 20），完成后返回聚合结果。
 * 前端通过再次点击按钮来处理下一批，或配合 concept_relation_jobs 的历史展示增量进度。
 *
 * POST Body（JSON）：
 *   {
 *     "mode": "never" | "all",     // 可选，默认 never；从未成功分析过 vs 所有已发布
 *     "limit": 5,                  // 可选，本批 source 数量上限（1~20），默认 5
 *     "candidate_limit": 20,       // 可选，每个 source 自动选候选时的上限，默认 20
 *     "max_per_source": 10         // 可选，AI 返回条数上限（覆盖 settings 默认值）
 *   }
 *
 * 响应：Response::success 聚合统计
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

// 批量调用可能跑很久（默认 5 个 × 5min = 25min），再留余量做入库
@set_time_limit(1800);

try {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];

    $mode = in_array(($input['mode'] ?? 'never'), ['never', 'all'], true) ? $input['mode'] : 'never';
    $limit = isset($input['limit']) ? max(1, min(20, (int)$input['limit'])) : 5;

    $candidateLimit = isset($input['candidate_limit']) && (int)$input['candidate_limit'] > 0
        ? min(50, (int)$input['candidate_limit'])
        : 20;

    $maxPer = isset($input['max_per_source']) && (int)$input['max_per_source'] > 0
        ? min(30, (int)$input['max_per_source'])
        : AuthService::getSettingInt('content.graph_max_relations_per_concept', 10);

    $operatorId = SessionManager::getUserId();
    $service    = new RelationGenerationService();

    // 1. 选本批要处理的 source
    $sources = $service->pickBatchSources($mode, $limit);
    if (empty($sources)) {
        Response::success([
            'mode'          => $mode,
            'processed'     => 0,
            'success_count' => 0,
            'failed_count'  => 0,
            'total_saved'   => 0,
            'results'       => [],
        ], $mode === 'never'
            ? '没有新的未分析概念（可切换到 "all" 重新全量分析）'
            : '没有可分析的已发布概念');
        exit;
    }

    AppLogger::info('RELATION_GEN_BATCH_START', [
        'mode'           => $mode,
        'source_count'   => count($sources),
        'candidate_lim'  => $candidateLimit,
        'max_per_source' => $maxPer,
        'operator'       => $operatorId,
    ]);

    // 2. 逐个处理
    $results = [];
    $successCount = 0;
    $failedCount = 0;
    $totalSaved = 0;

    foreach ($sources as $src) {
        $candidates = $service->pickAutoCandidates($src, $candidateLimit);
        $r = $service->generateForSource($src, $candidates, $maxPer, $operatorId);
        $results[] = $r;
        if ($r['status'] === 'success') {
            $successCount++;
            $totalSaved += (int)($r['saved'] ?? 0);
        } else {
            $failedCount++;
        }
    }

    AppLogger::info('RELATION_GEN_BATCH_DONE', [
        'mode'          => $mode,
        'processed'     => count($sources),
        'success'       => $successCount,
        'failed'        => $failedCount,
        'total_saved'   => $totalSaved,
    ]);

    Response::success([
        'mode'          => $mode,
        'processed'     => count($sources),
        'success_count' => $successCount,
        'failed_count'  => $failedCount,
        'total_saved'   => $totalSaved,
        'results'       => $results,
    ], "本批处理 {$successCount} 成功 / {$failedCount} 失败，累计入库 {$totalSaved} 条关系");
} catch (Exception $e) {
    AppLogger::error('RELATION_GEN_BATCH_ERROR', [
        'message' => $e->getMessage(),
        'trace'   => $e->getTraceAsString(),
    ]);
    Response::error('SERVER_ERROR', '批量关系生成失败，请查看日志', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
