<?php
/**
 * @file AILedgerService.php
 * @brief AI 调用账本服务 — 7+1 模式（永久总量 + 近 7 天每日滚动）
 *
 * 每次 LLM 实际请求完成后调用 record()，写入时聚合（UPSERT 增量）。
 * 每日数据仅保留近 7 天，超出自动清理。
 */

class AILedgerService
{
    private PDO $pdo;

    private const VALID_CALL_TYPES = ['concept_gen', 'deep_parse', 'qna', 'learning_path', 'relation_gen'];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * 记录一次 AI 调用（仅在实际发出 LLM 请求后调用）
     *
     * @param string $callType 调用类型：concept_gen | deep_parse | qna | learning_path | relation_gen
     * @param int    $userId   用户 ID（null 表示匿名/系统调用）
     */
    public function record(string $callType, ?int $userId): void
    {
        if (!in_array($callType, self::VALID_CALL_TYPES, true)) {
            return;
        }

        $today = date('Y-m-d');

        // 1. 全站永久总量 +1
        $this->upsertTotal(null, $callType);

        // 2. 用户永久总量 +1
        if ($userId !== null) {
            $this->upsertTotal($userId, $callType);
        }

        // 3. 全站每日统计 +1
        $this->upsertDaily($today, null, $callType);

        // 4. 用户每日统计 +1
        if ($userId !== null) {
            $this->upsertDaily($today, $userId, $callType);
        }

        // 5. 清理 7 天外每日明细（概率触发，避免每次都查）
        if (mt_rand(1, 10) === 1) {
            $this->cleanupOldDaily();
        }
    }

    /**
     * 查询 AI 调用统计数据（供数据仪表盘使用）
     */
    public function getStats(): array
    {
        // 全站历史总量
        $globalTotal = (int)$this->pdo->query(
            "SELECT COALESCE(SUM(call_count), 0) FROM ai_call_totals WHERE user_id IS NULL"
        )->fetchColumn();

        // 按类型分组的全站总量
        $byType = $this->pdo->query(
            "SELECT call_type, call_count FROM ai_call_totals WHERE user_id IS NULL ORDER BY call_type"
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        // 近 7 天每日全站趋势
        $sixDaysAgo = date('Y-m-d', time() - 518400);
        $stmt = $this->pdo->prepare(
            "SELECT stat_date, COALESCE(SUM(call_count), 0) AS cnt
             FROM ai_call_daily
             WHERE user_id IS NULL AND stat_date >= :sixDaysAgo
             GROUP BY stat_date ORDER BY stat_date"
        );
        $stmt->execute([':sixDaysAgo' => $sixDaysAgo]);
        $trend = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        return [
            'global_total' => $globalTotal,
            'by_type'      => $byType ?: [],
            'daily_trend'  => $trend ?: [],
        ];
    }

    /**
     * 查询单个用户的 AI 调用统计
     */
    public function getUserStats(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(call_count), 0) FROM ai_call_totals WHERE user_id = :uid"
        );
        $stmt->execute([':uid' => $userId]);
        $total = (int)$stmt->fetchColumn();

        return ['user_total' => $total];
    }

    private function upsertTotal(?int $userId, string $callType): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO ai_call_totals (user_id, call_type, call_count)
            VALUES (:uid, :ct, 1)
            ON CONFLICT(user_id, call_type) DO UPDATE SET
                call_count = call_count + 1, updated_at = :now
        ");
        $stmt->execute([':uid' => $userId, ':ct' => $callType, ':now' => app_now()]);
    }

    private function upsertDaily(string $date, ?int $userId, string $callType): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO ai_call_daily (stat_date, user_id, call_type, call_count)
            VALUES (:d, :uid, :ct, 1)
            ON CONFLICT(stat_date, user_id, call_type) DO UPDATE SET
                call_count = call_count + 1
        ");
        $stmt->execute([':d' => $date, ':uid' => $userId, ':ct' => $callType]);
    }

    private function cleanupOldDaily(): void
    {
        $sevenDaysAgo = date('Y-m-d', time() - 604800);
        $this->pdo->prepare("DELETE FROM ai_call_daily WHERE stat_date < :d")
            ->execute([':d' => $sevenDaysAgo]);
    }
}
