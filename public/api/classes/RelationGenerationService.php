<?php
/**
 * @file RelationGenerationService.php
 * @brief AI 关系生成服务 — 统一封装「对单个源概念跑一次完整生成」的流程
 *        让 single / batch 两个 API 共享核心逻辑
 *
 * 单次调用完整流程：
 *   1. 从 concept_nodes 取 source 的 base_explanation
 *   2. 写 concept_relation_jobs（status=running）
 *   3. 调 LLMClient::generateRelationsJSON
 *   4. 成功：batchUpsertForSource 入库 + AILedger 记一次 + 更新 job 为 success
 *   5. 失败：更新 job 为 failed + 错误信息
 *   6. 返回结构化结果（不抛异常，方便批量循环使用）
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/LLMClient.php';
require_once __DIR__ . '/ConceptRelationRepository.php';
require_once __DIR__ . '/AILedgerService.php';
require_once __DIR__ . '/AuthService.php';

class RelationGenerationService
{
    private PDO $pdo;
    private ConceptRelationRepository $repo;
    private AILedgerService $ledger;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo    = $pdo ?: Database::getInstance()->getPDO();
        $this->repo   = new ConceptRelationRepository();
        $this->ledger = new AILedgerService($this->pdo);
    }

    /**
     * 对单个源概念跑完整的 AI 关系生成流程
     *
     * @param string   $source       源概念 keyword（必须已存在于 concept_nodes）
     * @param string[] $candidates   候选 keyword 列表（已去重去 source）
     * @param int      $maxPerSource AI 返回上限 + 入库截断阈值
     * @param ?int     $operatorId   触发的管理员 user_id
     *
     * @return array{
     *   status:'success'|'failed',
     *   job_id:int,
     *   source_keyword:string,
     *   candidate_count:int,
     *   ai_returned:int,
     *   saved:int,
     *   error?:string,
     *   auto_published?:bool,
     *   final_status?:string,
     *   schema_rejected?:array,
     *   repo_rejected?:array,
     *   preview?:array,
     * }
     */
    public function generateForSource(
        string $source,
        array $candidates,
        int $maxPerSource,
        ?int $operatorId
    ): array {
        // 1. 校验 source + 取 base_explanation
        $stmt = $this->pdo->prepare(
            "SELECT base_explanation FROM concept_nodes WHERE keyword = :k LIMIT 1"
        );
        $stmt->execute([':k' => $source]);
        $sourceExpl = $stmt->fetchColumn();
        if ($sourceExpl === false) {
            $jobId = $this->createJob($source, $operatorId);
            $this->markJobFailed($jobId, "源概念「{$source}」不存在于 concept_nodes");
            return [
                'status'          => 'failed',
                'job_id'          => $jobId,
                'source_keyword'  => $source,
                'candidate_count' => 0,
                'ai_returned'     => 0,
                'saved'           => 0,
                'error'           => "源概念「{$source}」不存在",
            ];
        }

        // 2. 候选校验
        $candidates = $this->sanitizeCandidates($candidates, $source);
        if (empty($candidates)) {
            $jobId = $this->createJob($source, $operatorId);
            $this->markJobFailed($jobId, '候选列表为空（全部被过滤）');
            return [
                'status'          => 'failed',
                'job_id'          => $jobId,
                'source_keyword'  => $source,
                'candidate_count' => 0,
                'ai_returned'     => 0,
                'saved'           => 0,
                'error'           => '候选列表为空',
            ];
        }

        // 3. 读配置
        //   - auto_publish_ai_relations: 一刀切开关（旧行为，向后兼容）
        //   - graph_auto_approve_threshold: 高置信度自动审批阈值（细粒度，M5 新增）
        $autoPublish = AuthService::getSettingBool('content.auto_publish_ai_relations', false);
        $autoApproveThreshold = AuthService::getSettingFloat('content.graph_auto_approve_threshold', 0.9);
        $finalStatus = $autoPublish
            ? ConceptRelationRepository::STATUS_PUBLISHED
            : ConceptRelationRepository::STATUS_PENDING;

        // 4. 建 job
        $jobId = $this->createJob($source, $operatorId);

        AppLogger::info('RELATION_GEN_START', [
            'job_id'         => $jobId,
            'source'         => $source,
            'candidate_n'    => count($candidates),
            'max_per_source' => $maxPerSource,
            'operator'       => $operatorId,
        ]);

        // 5. 调 AI
        try {
            $llm = LLMClient::getInstance();
            $aiResult = $llm->generateRelationsJSON(
                $source,
                (string)$sourceExpl,
                $candidates,
                $maxPerSource
            );
        } catch (Throwable $e) {
            $this->markJobFailed($jobId, 'LLM 异常：' . $e->getMessage());
            return [
                'status'          => 'failed',
                'job_id'          => $jobId,
                'source_keyword'  => $source,
                'candidate_count' => count($candidates),
                'ai_returned'     => 0,
                'saved'           => 0,
                'error'           => 'LLM 异常：' . $e->getMessage(),
            ];
        }

        if (!is_array($aiResult) || ($aiResult['status'] ?? '') !== 'success') {
            $msg = (string)($aiResult['message'] ?? 'AI 调用失败');
            $this->markJobFailed($jobId, $msg);
            AppLogger::warning('RELATION_GEN_LLM_FAIL', ['job_id' => $jobId, 'source' => $source, 'message' => $msg]);
            return [
                'status'          => 'failed',
                'job_id'          => $jobId,
                'source_keyword'  => $source,
                'candidate_count' => count($candidates),
                'ai_returned'     => 0,
                'saved'           => 0,
                'error'           => $msg,
            ];
        }

        // 6. 字段名映射 + 按 confidence 打 status（高置信度自动审批）
        $autoApprovedCount = 0;
        $forRepo = [];
        foreach ($aiResult['data'] as $r) {
            $conf = (float)($r['confidence'] ?? 0);
            // 自动审批策略：autoPublish 开关打开 OR confidence ≥ 阈值 → published
            $perStatus = null;
            if ($autoPublish || $conf >= $autoApproveThreshold) {
                $perStatus = ConceptRelationRepository::STATUS_PUBLISHED;
                if (!$autoPublish && $conf >= $autoApproveThreshold) {
                    $autoApprovedCount++;
                }
            }
            $forRepo[] = [
                'target'      => $r['target_keyword'],
                'type'        => $r['relation_type'],
                'description' => $r['description'] ?? null,
                'confidence'  => $conf,
                'status'      => $perStatus,  // null 时回退 batch 的 defaultStatus
            ];
        }

        try {
            $repoResult = $this->repo->batchUpsertForSource(
                $source, $forRepo, $maxPerSource, $finalStatus, $operatorId
            );
        } catch (Throwable $e) {
            $this->markJobFailed($jobId, '入库异常：' . $e->getMessage());
            AppLogger::error('RELATION_GEN_DB_FAIL', ['job_id' => $jobId, 'error' => $e->getMessage()]);
            return [
                'status'          => 'failed',
                'job_id'          => $jobId,
                'source_keyword'  => $source,
                'candidate_count' => count($candidates),
                'ai_returned'     => count($aiResult['data']),
                'saved'           => 0,
                'error'           => '入库异常：' . $e->getMessage(),
            ];
        }

        // 7. 记一次 ledger
        $this->ledger->record('relation_gen', $operatorId);

        // 8. 更新 job 为成功
        $this->pdo->prepare("
            UPDATE concept_relation_jobs
            SET status = 'success',
                relations_count = :total,
                relations_saved = :saved,
                finished_at = :now
            WHERE id = :id
        ")->execute([
            ':total' => count($aiResult['data']),
            ':saved' => $repoResult['saved'],
            ':now'   => app_now(),
            ':id'    => $jobId,
        ]);

        AppLogger::info('RELATION_GEN_SUCCESS', [
            'job_id'             => $jobId,
            'source'             => $source,
            'ai_returned'        => count($aiResult['data']),
            'saved'              => $repoResult['saved'],
            'auto_approved'      => $autoApprovedCount,
            'auto_approve_thr'   => $autoApproveThreshold,
            'schema_rejected'    => count($aiResult['rejected'] ?? []),
            'repo_rejected'      => count($repoResult['rejected'] ?? []),
        ]);

        return [
            'status'                => 'success',
            'job_id'                => $jobId,
            'source_keyword'        => $source,
            'candidate_count'       => count($candidates),
            'ai_returned'           => count($aiResult['data']),
            'saved'                 => $repoResult['saved'],
            'auto_published'        => $autoPublish,
            'auto_approve_threshold'=> $autoApproveThreshold,
            'auto_approved_count'   => $autoApprovedCount,
            'final_status'          => $finalStatus,
            'schema_rejected'       => $aiResult['rejected'] ?? [],
            'repo_rejected'         => $repoResult['rejected'] ?? [],
            'preview'               => array_slice($aiResult['data'], 0, 10),
        ];
    }

    /**
     * 从 concept_nodes 自动挑候选（最近 N 个已发布的，排除源概念自身）
     *
     * @return string[]
     */
    public function pickAutoCandidates(string $source, int $limit): array
    {
        $stmt = $this->pdo->prepare("
            SELECT cn.keyword
            FROM concept_nodes cn
            LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
            WHERE cn.keyword != :src
              AND (cm.status IS NULL OR cm.status = 'published')
            ORDER BY cn.id DESC
            LIMIT :lim
        ");
        $stmt->bindValue(':src', $source, PDO::PARAM_STR);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'keyword');
    }

    /**
     * 选择批量处理的 source 列表
     *
     *  - mode=never : 从未有成功 job 的已发布概念
     *  - mode=all   : 最近的已发布概念（不管是否分析过）
     *
     * @return string[]
     */
    public function pickBatchSources(string $mode, int $limit): array
    {
        $limit = max(1, min(50, $limit));
        if ($mode === 'never') {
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
                WHERE (cm.status IS NULL OR cm.status = 'published')
                  AND j.last_success IS NULL
                ORDER BY cn.id DESC
                LIMIT :lim
            ";
        } else { // all
            $sql = "
                SELECT cn.keyword
                FROM concept_nodes cn
                LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
                WHERE (cm.status IS NULL OR cm.status = 'published')
                ORDER BY cn.id DESC
                LIMIT :lim
            ";
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'keyword');
    }

    /**
     * 清洗候选：去空、去重、去 source
     *
     * @return string[]
     */
    private function sanitizeCandidates(array $candidates, string $source): array
    {
        $out = [];
        foreach ($candidates as $c) {
            $c = trim((string)$c);
            if ($c === '' || $c === $source) continue;
            $out[$c] = true;
        }
        return array_keys($out);
    }

    /**
     * 新建 job 行，返回 id
     */
    private function createJob(string $source, ?int $operatorId): int
    {
        $this->pdo->prepare("
            INSERT INTO concept_relation_jobs
                (target_keyword, status, triggered_by, triggered_at)
            VALUES (:k, 'running', :uid, :now)
        ")->execute([':k' => $source, ':uid' => $operatorId, ':now' => app_now()]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * 把 job 标记为失败（尽可能不抛异常，方便在 catch 里用）
     */
    private function markJobFailed(int $jobId, string $msg): void
    {
        try {
            $this->pdo->prepare("
                UPDATE concept_relation_jobs
                SET status = 'failed', error_message = :em, finished_at = :now
                WHERE id = :id
            ")->execute([':em' => mb_substr($msg, 0, 500), ':now' => app_now(), ':id' => $jobId]);
        } catch (Throwable $e) {
            AppLogger::error('MARK_JOB_FAILED_ERROR', ['job_id' => $jobId, 'error' => $e->getMessage()]);
        }
    }
}
