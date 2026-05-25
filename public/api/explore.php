<?php
/**
 * @file explore.php
 * @brief 接口1：概念探索 - 按 (user_id, keyword, chain_signature) 隔离的概念视图
 * @version 4.0.0
 *
 * 关键变更（v4.0.0 链路化重构）：
 *   - 同一 keyword 在不同链路下拥有独立的 base_explanation / branches / deep_explanation。
 *   - 入参 chain 为空且用户之前访问过此 keyword 的非空链路时，**自动恢复**那条链路（restored_chain=true）。
 *   - concept_nodes 仅作为 keyword registry / 全局星图 / 搜索快照 / 后台审核 兜底，不再被探索面板直接读。
 *
 * @method GET
 * @param string $_GET['concept']  概念名称
 * @param string $_GET['chain']    可选，前序节点链路（逗号分隔；无则视为"无链路上下文"或触发恢复）
 * @param string $_GET['reason']   可选，从父概念到该概念的过渡说明（用于 prompt）
 * @return JSON {
 *   keyword, base_explanation, branches, deep_explanation,
 *   chain: ["商品","价值"],          // 实际生效的链路（前端权威）
 *   restored_chain: bool             // 是否由系统自动恢复
 * }
 */

require_once __DIR__ . '/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Client-Id');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/classes/SessionManager.php';
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/LLMClient.php';
require_once __DIR__ . '/classes/AuthService.php';
require_once __DIR__ . '/classes/AILedgerService.php';
require_once __DIR__ . '/classes/HistoryRepository.php';
require_once __DIR__ . '/classes/ChainSignature.php';
require_once __DIR__ . '/classes/UserConceptPathRepository.php';

try {
    // 1. 入参
    $conceptName = isset($_GET['concept']) ? trim($_GET['concept']) : '';
    if ($conceptName === '') {
        Response::error('VALIDATION_FAILED', '概念名称不能为空', 400);
    }
    $reason = isset($_GET['reason']) ? trim($_GET['reason']) : '';

    $rawChain    = $_GET['chain'] ?? '';
    $chainArr    = ChainSignature::fromRequest($rawChain); // 前序节点（不含末端）
    $userId      = (int) SessionManager::getUserId();
    // fresh=1 表示用户主动"重置链路"，本次访问以无链路上下文为根，不触发自动恢复
    $skipRestore = isset($_GET['fresh']) && $_GET['fresh'] === '1';

    $db    = Database::getInstance();
    $pdo   = $db->getPDO();
    $repo  = new UserConceptPathRepository($pdo);

    // 2. 链路恢复：入参 chain 为空 且 未指定 fresh=1 时，若用户之前访问过此 keyword 的某条非空链路则恢复
    $restoredChain = false;
    if (empty($chainArr) && !$skipRestore) {
        $latest = $repo->findLatestForKeyword($userId, $conceptName);
        if ($latest !== null) {
            $latestChain = UserConceptPathRepository::decodeChain($latest);
            // chain_json 是含末端的完整链；恢复用前序部分
            $latestPrefix = $latestChain;
            if (!empty($latestPrefix) && end($latestPrefix) === $conceptName) {
                array_pop($latestPrefix);
            }
            if (!empty($latestPrefix)) {
                $chainArr = $latestPrefix;
                $restoredChain = true;
            }
        }
    }

    $chainSignature = ChainSignature::compute($chainArr);
    $fullChain      = array_merge($chainArr, [$conceptName]); // 含末端，作为 chain_json 存
    $chainCsv       = implode(',', $chainArr); // LLM 仍按逗号串接收（保持 LLMClient 接口稳定）

    // 3. 命中读：(user_id, keyword, chain_signature)
    $row = $repo->find($userId, $conceptName, $chainSignature);
    if ($row !== null) {
        $repo->touchVisited((int) $row['id']);

        recordUserHistorySafe($conceptName, 'search');

        Response::success([
            'keyword'           => $row['keyword'],
            'base_explanation'  => (string) ($row['base_explanation'] ?? ''),
            'branches'          => json_decode($row['branches_json'] ?: '[]', true) ?: [],
            'deep_explanation'  => (string) ($row['deep_explanation'] ?? ''),
            'chain'             => $chainArr,
            'restored_chain'    => $restoredChain,
        ], $restoredChain ? '已恢复上次探索路径' : '从缓存加载');
    }

    // 4. 未命中：检查 AI 实时生成开关
    if (!AuthService::isRealtimeGenerationEnabled()) {
        Response::error('AI_GENERATION_DISABLED', 'AI 实时生成功能已被管理员关闭，仅可浏览已有缓存');
    }

    // 5. 每用户每日 AI 总调用上限
    AuthService::enforceDailyUserLimit($userId);

    AppLogger::info('AI_CONCEPT_GENERATION_START', [
        'concept' => $conceptName,
        'chain_signature' => $chainSignature,
    ]);

    // 6. 调 AI 生成 base + branches（带 chain 上下文）
    $llmClient = LLMClient::getInstance();
    $result    = $llmClient->generateConceptJSON($conceptName, $chainCsv, $reason);

    if (!is_array($result) || !isset($result['status'])) {
        throw new RuntimeException('大模型返回格式异常');
    }

    if ($result['status'] === 'error') {
        AppLogger::warning('AI_CONCEPT_GENERATION_FAILED', [
            'concept' => $conceptName,
            'reason'  => $result['message'],
        ]);
        Response::error('LLM_REQUEST_FAILED', $result['message'] ?? '大模型调用失败');
    }

    $generatedData = $result['data'];
    if (!isset($generatedData['base_explanation']) || !isset($generatedData['branches'])) {
        AppLogger::error('AI_CONCEPT_DATA_INCOMPLETE', [
            'concept'        => $conceptName,
            'received_keys'  => array_keys($generatedData),
        ]);
        Response::error('LLM_RESPONSE_INVALID', 'AI返回的数据格式不完整');
    }

    $baseExplanation = (string) $generatedData['base_explanation'];
    $branchesJson    = json_encode($generatedData['branches'], JSON_UNESCAPED_UNICODE);
    if ($branchesJson === false) {
        $branchesJson = '[]';
    }

    // 7. 记录账本
    $ledger = new AILedgerService($pdo);
    $ledger->record('concept_gen', $userId);

    // 8. 写入 user_concept_paths（用户私有视图）
    try {
        $newId = $repo->create(
            $userId,
            $conceptName,
            $fullChain,
            $chainSignature,
            $baseExplanation,
            $branchesJson
        );
    } catch (PDOException $e) {
        // UNIQUE 冲突（极端并发场景），fallback 读取已有记录
        AppLogger::warning('UCP_CREATE_CONFLICT_FALLBACK_READ', [
            'concept' => $conceptName,
            'sig'     => $chainSignature,
            'error'   => $e->getMessage(),
        ]);
        $row = $repo->find($userId, $conceptName, $chainSignature);
        if ($row === null) {
            throw $e;
        }
        $newId = (int) $row['id'];
        $baseExplanation = (string) $row['base_explanation'];
        $branchesJson    = (string) $row['branches_json'];
    }

    // 9. 兜底：concept_nodes 仍作为 keyword registry / 全局搜索 / 后台审核
    //    若该 keyword 是首次进入系统，插入一份"代表版"；已有则不覆盖
    if ($db->queryConcept($conceptName) === null) {
        try {
            $db->insertConcept($conceptName, $baseExplanation, $branchesJson);
        } catch (PDOException $ignored) {
            // 极端并发：另一请求抢先插入，无视
        }

        // 第一发现者
        $pdo->prepare("
            INSERT OR IGNORE INTO concept_discoveries
                (keyword, discoverer_id, discovered_at, trigger_keyword)
            VALUES (:k, :uid, :now, :tk)
        ")->execute([
            ':k'   => $conceptName,
            ':uid' => $userId,
            ':tk'  => $conceptName,
            ':now' => app_now(),
        ]);

        // 状态：根据自动发布开关
        $newStatus = AuthService::isAutoPublishAIEnabled() ? 'published' : 'pending_review';
        $db->setConceptMetadata($conceptName, $newStatus, 'ai_realtime');
    }

    AppLogger::info('AI_CONCEPT_GENERATION_SUCCESS', [
        'concept' => $conceptName,
        'chain_signature' => $chainSignature,
    ]);

    recordUserHistorySafe($conceptName, 'search');

    // 10. 响应
    Response::success([
        'keyword'           => $conceptName,
        'base_explanation'  => $baseExplanation,
        'branches'          => json_decode($branchesJson, true) ?: [],
        'deep_explanation'  => '',
        'chain'             => $chainArr,
        'restored_chain'    => $restoredChain,
    ], 'AI生成成功');

} catch (Throwable $exception) {
    AppLogger::error('EXPLORE_FAILED', [
        'message' => $exception->getMessage(),
        'trace'   => $exception->getTraceAsString(),
    ]);
    Response::error('SERVER_ERROR', '概念探索失败，请稍后重试', 500, AppConfig::isDebug() ? $exception->getMessage() : null);
}

/**
 * 记录用户浏览历史；静默失败，不影响主流程
 */
function recordUserHistorySafe(string $keyword, string $source = 'search'): void {
    try {
        $repo = new HistoryRepository(Database::getInstance()->getPDO());
        $repo->record((string) SessionManager::getUserId(), 'user', $keyword, $source);
    } catch (Exception $e) {
        AppLogger::warning('EXPLORE_HISTORY_RECORD_FAILED', [
            'keyword' => $keyword,
            'error'   => $e->getMessage(),
        ]);
    }
}
