<?php
/**
 * @file HistoryRepository.php
 * @brief 浏览历史数据仓储层
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 支持双模式：已登录用户(user_id+owner_type='user') / 匿名用户(client_id+owner_type='anonymous')
 */

require_once __DIR__ . '/../bootstrap.php';

class HistoryRepository {
    /** @var PDO */
    private $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * 记录一次浏览历史
     * 同一概念在短时间内重复浏览可合并（30分钟内不重复记录）
     *
     * @param string $ownerId   user_id 或 client_id
     * @param string $ownerType 'user' | 'anonymous'
     * @param string $keyword   概念名称
     * @param string $source    来源: 'node' | 'branch' | 'search' | 'favorite' | 'history'
     * @return bool
     */
    public function record($ownerId, $ownerType, $keyword, $source = 'node') {
        $keyword = trim($keyword);
        if (empty($keyword) || empty($ownerId)) {
            return false;
        }

        // 30分钟内同一概念不重复记录
        $now = app_now();
        $thirtyMinAgo = date('Y-m-d H:i:s', time() - 1800);

        if ($ownerType === 'user') {
            $checkSql = "SELECT id FROM user_history
                         WHERE user_id = ? AND owner_type = 'user' AND keyword = ? AND viewed_at > ?
                         LIMIT 1";
            $checkParams = [$ownerId, $keyword, $thirtyMinAgo];
            $insertSql = "INSERT INTO user_history (user_id, owner_type, keyword, source, viewed_at)
                          VALUES (?, 'user', ?, ?, ?)";
            $insertParams = [$ownerId, $keyword, $source, $now];
        } else {
            $checkSql = "SELECT id FROM user_history
                         WHERE client_id = ? AND owner_type = 'anonymous' AND keyword = ? AND viewed_at > ?
                         LIMIT 1";
            $checkParams = [$ownerId, $keyword, $thirtyMinAgo];
            $insertSql = "INSERT INTO user_history (client_id, owner_type, keyword, source, viewed_at)
                          VALUES (?, 'anonymous', ?, ?, ?)";
            $insertParams = [$ownerId, $keyword, $source, $now];
        }

        try {
            // 检查30分钟内是否已有记录
            $stmt = $this->pdo->prepare($checkSql);
            $stmt->execute($checkParams);
            if ($stmt->fetch()) {
                // 已有记录，更新时间戳（视为"再次查看"）
                $ok = $this->updateViewedAt($ownerId, $ownerType, $keyword);
                // 同步刷新 user_progress 的 last_viewed_at（不增加 view_count，避免 30 分钟内被多次拉高）
                if ($ok) {
                    $this->touchProgress($ownerId, $ownerType, $keyword, $now);
                }
                return $ok;
            }

            $stmt = $this->pdo->prepare($insertSql);
            $ok = $stmt->execute($insertParams);
            // 历史入库成功后，同步 upsert user_progress（脱离历史的持久学习进度）
            if ($ok) {
                $this->upsertProgress($ownerId, $ownerType, $keyword, $source, $now);
            }
            return $ok;
        } catch (PDOException $e) {
            AppLogger::error('HISTORY_RECORD_FAIL', [
                'error' => $e->getMessage(),
                'keyword' => $keyword,
                'owner_type' => $ownerType
            ]);
            return false;
        }
    }

    /**
     * Upsert user_progress：若已有 (owner, keyword) 行则 view_count+1 并更新 last_viewed_at；
     * 否则新建一条 view_count=1 的记录。
     *
     * 内部使用，调用方需保证参数已校验。失败时仅记录日志，不抛——因为历史已写入，进度退化不该阻断主流程。
     *
     * @param string $ownerId
     * @param string $ownerType  'user' | 'anonymous'
     * @param string $keyword
     * @param string $source
     * @param string $nowIso     当前时间（与 history 同一时间戳）
     */
    private function upsertProgress($ownerId, $ownerType, $keyword, $source, $nowIso) {
        try {
            if ($ownerType === 'user') {
                $sel = "SELECT id, view_count FROM user_progress
                        WHERE owner_type = 'user' AND user_id = ? AND keyword = ?";
                $selParams = [$ownerId, $keyword];
                $insSql = "INSERT INTO user_progress
                              (user_id, client_id, owner_type, keyword, source, view_count, first_viewed_at, last_viewed_at)
                           VALUES (?, NULL, 'user', ?, ?, 1, ?, ?)";
                $insParams = [$ownerId, $keyword, $source, $nowIso, $nowIso];
            } else {
                $sel = "SELECT id, view_count FROM user_progress
                        WHERE owner_type = 'anonymous' AND client_id = ? AND keyword = ?";
                $selParams = [$ownerId, $keyword];
                $insSql = "INSERT INTO user_progress
                              (user_id, client_id, owner_type, keyword, source, view_count, first_viewed_at, last_viewed_at)
                           VALUES (NULL, ?, 'anonymous', ?, ?, 1, ?, ?)";
                $insParams = [$ownerId, $keyword, $source, $nowIso, $nowIso];
            }

            $stmt = $this->pdo->prepare($sel);
            $stmt->execute($selParams);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $this->pdo->prepare(
                    "UPDATE user_progress
                     SET view_count = view_count + 1, last_viewed_at = ?
                     WHERE id = ?"
                )->execute([$nowIso, $row['id']]);
            } else {
                $this->pdo->prepare($insSql)->execute($insParams);
            }
        } catch (PDOException $e) {
            AppLogger::error('PROGRESS_UPSERT_FAIL', [
                'error' => $e->getMessage(),
                'keyword' => $keyword,
                'owner_type' => $ownerType
            ]);
        }
    }

    /**
     * 仅刷新 user_progress.last_viewed_at（用于 30 分钟去重窗口内的"重复访问"）。
     * 不增加 view_count，避免短时间内疯狂刷高数字。
     *
     * @param string $ownerId
     * @param string $ownerType
     * @param string $keyword
     * @param string $nowIso
     */
    private function touchProgress($ownerId, $ownerType, $keyword, $nowIso) {
        try {
            if ($ownerType === 'user') {
                $sql = "UPDATE user_progress SET last_viewed_at = ?
                        WHERE owner_type = 'user' AND user_id = ? AND keyword = ?";
                $params = [$nowIso, $ownerId, $keyword];
            } else {
                $sql = "UPDATE user_progress SET last_viewed_at = ?
                        WHERE owner_type = 'anonymous' AND client_id = ? AND keyword = ?";
                $params = [$nowIso, $ownerId, $keyword];
            }
            $this->pdo->prepare($sql)->execute($params);
        } catch (PDOException $e) {
            // 静默：进度刷新失败不应阻断主流程
        }
    }

    /**
     * 列出某用户的浏览历史（按时间倒序）
     *
     * @param string $ownerId
     * @param string $ownerType
     * @param int    $limit
     * @param int    $offset
     * @return array
     */
    public function listByOwner($ownerId, $ownerType = 'anonymous', $limit = 50, $offset = 0) {
        if ($ownerType === 'user') {
            $sql = "SELECT id, keyword, source, viewed_at
                    FROM user_history
                    WHERE user_id = ? AND owner_type = 'user'
                    ORDER BY viewed_at DESC
                    LIMIT ? OFFSET ?";
            $params = [$ownerId, $limit, $offset];
        } else {
            $sql = "SELECT id, keyword, source, viewed_at
                    FROM user_history
                    WHERE client_id = ? AND owner_type = 'anonymous'
                    ORDER BY viewed_at DESC
                    LIMIT ? OFFSET ?";
            $params = [$ownerId, $limit, $offset];
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 删除单条历史记录
     *
     * @param int    $historyId
     * @param string $ownerId
     * @param string $ownerType
     * @return bool
     */
    public function remove($historyId, $ownerId, $ownerType = 'anonymous') {
        if ($ownerType === 'user') {
            $sql = "DELETE FROM user_history WHERE id = ? AND user_id = ? AND owner_type = 'user'";
            $params = [$historyId, $ownerId];
        } else {
            $sql = "DELETE FROM user_history WHERE id = ? AND client_id = ? AND owner_type = 'anonymous'";
            $params = [$historyId, $ownerId];
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /**
     * 清空某用户的全部历史
     *
     * @param string $ownerId
     * @param string $ownerType
     * @return bool
     */
    public function clearByOwner($ownerId, $ownerType = 'anonymous') {
        if ($ownerType === 'user') {
            $sql = "DELETE FROM user_history WHERE user_id = ? AND owner_type = 'user'";
            $params = [$ownerId];
        } else {
            $sql = "DELETE FROM user_history WHERE client_id = ? AND owner_type = 'anonymous'";
            $params = [$ownerId];
        }

        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($params);
    }

    /**
     * 按 keyword 抹除某 owner 的全部历史痕迹：
     * 同时清 user_history（明细）与 user_progress（聚合），保证 listRecentUnique 不再返回该 keyword。
     *
     * @param string $ownerId
     * @param string $ownerType  'user' | 'anonymous'
     * @param string $keyword
     * @return bool 是否有任意一行被删除
     */
    public function removeByKeyword($ownerId, $ownerType, $keyword) {
        $keyword = trim((string) $keyword);
        if ($keyword === '' || empty($ownerId)) {
            return false;
        }

        if ($ownerType === 'user') {
            $histSql = "DELETE FROM user_history WHERE user_id = ? AND owner_type = 'user' AND keyword = ?";
            $progSql = "DELETE FROM user_progress WHERE user_id = ? AND owner_type = 'user' AND keyword = ?";
        } else {
            $histSql = "DELETE FROM user_history WHERE client_id = ? AND owner_type = 'anonymous' AND keyword = ?";
            $progSql = "DELETE FROM user_progress WHERE client_id = ? AND owner_type = 'anonymous' AND keyword = ?";
        }

        $totalAffected = 0;
        try {
            $this->pdo->beginTransaction();

            $h = $this->pdo->prepare($histSql);
            $h->execute([$ownerId, $keyword]);
            $totalAffected += $h->rowCount();

            $p = $this->pdo->prepare($progSql);
            $p->execute([$ownerId, $keyword]);
            $totalAffected += $p->rowCount();

            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $totalAffected > 0;
    }

    /**
     * 获取最近浏览的概念列表（去重，只返回最新的一条）
     *
     * @param string $ownerId
     * @param string $ownerType
     * @param int    $limit
     * @return array
     */
    public function listRecentUnique($ownerId, $ownerType = 'anonymous', $limit = 20) {
        if ($ownerType === 'user') {
            $sql = "SELECT keyword, last_viewed_at, source
                    FROM user_progress
                    WHERE owner_type = 'user' AND user_id = ?
                    ORDER BY last_viewed_at DESC
                    LIMIT ?";
        } else {
            $sql = "SELECT keyword, last_viewed_at, source
                    FROM user_progress
                    WHERE owner_type = 'anonymous' AND client_id = ?
                    ORDER BY last_viewed_at DESC
                    LIMIT ?";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$ownerId, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 迁移匿名历史到用户账号（登录后调用）
     *
     * @param string $clientId 匿名设备ID
     * @param int    $userId   登录用户ID
     * @return int 迁移的记录数
     */
    public function migrateAnonymousToUser($clientId, $userId) {
        // 先查该匿名用户有哪些概念的历史
        $stmt = $this->pdo->prepare(
            "SELECT keyword, MAX(viewed_at) as viewed_at, source
             FROM user_history
             WHERE client_id = ? AND owner_type = 'anonymous'
             GROUP BY keyword"
        );
        $stmt->execute([$clientId]);
        $anonymousRecords = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($anonymousRecords)) {
            return 0;
        }

        $migratedCount = 0;
        $insertStmt = $this->pdo->prepare(
            "INSERT INTO user_history (user_id, owner_type, keyword, source, viewed_at)
             VALUES (?, 'user', ?, ?, ?)
             ON CONFLICT DO NOTHING"
        );

        foreach ($anonymousRecords as $record) {
            try {
                $insertStmt->execute([$userId, $record['keyword'], $record['source'], $record['viewed_at']]);
                $migratedCount++;
            } catch (PDOException $e) {
                // 忽略重复冲突
            }
        }

        // 删除已迁移的匿名记录
        $this->pdo->prepare(
            "DELETE FROM user_history WHERE client_id = ? AND owner_type = 'anonymous'"
        )->execute([$clientId]);

        // 同步迁移 user_progress：匿名 client_id 的进度行 → 该用户
        // 处理同 keyword 在 user 与 anonymous 同时存在的情况：合并到 user 行后删除匿名行
        $this->migrateProgressFromClientToUser($clientId, $userId);

        return $migratedCount;
    }

    /**
     * 把 client_id 名下的 user_progress 行迁移给 userId。同 keyword 已存在用户行时合并。
     * 失败任意一行都不抛——属增强迁移，主历史迁移已成功。
     */
    private function migrateProgressFromClientToUser($clientId, $userId) {
        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, keyword, source, view_count, first_viewed_at, last_viewed_at
                 FROM user_progress
                 WHERE owner_type = 'anonymous' AND client_id = ?"
            );
            $stmt->execute([$clientId]);
            $anonRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($anonRows)) return;

            $selectUser = $this->pdo->prepare(
                "SELECT id, view_count, first_viewed_at, last_viewed_at
                 FROM user_progress
                 WHERE owner_type = 'user' AND user_id = ? AND keyword = ?"
            );
            $promote = $this->pdo->prepare(
                "UPDATE user_progress
                 SET user_id = ?, client_id = NULL, owner_type = 'user'
                 WHERE id = ?"
            );
            $mergeUpdate = $this->pdo->prepare(
                "UPDATE user_progress
                 SET view_count = ?, first_viewed_at = ?, last_viewed_at = ?
                 WHERE id = ?"
            );
            $deleteAnon = $this->pdo->prepare("DELETE FROM user_progress WHERE id = ?");

            foreach ($anonRows as $row) {
                $selectUser->execute([$userId, $row['keyword']]);
                $userRow = $selectUser->fetch(PDO::FETCH_ASSOC);
                if (!$userRow) {
                    // 用户名下还没有这个 keyword：直接把匿名行升级为 user 行
                    $promote->execute([$userId, $row['id']]);
                } else {
                    // 用户名下已有此 keyword：合并 view_count + 取首次/最近时间的极值
                    $mergedCount = (int)$userRow['view_count'] + (int)$row['view_count'];
                    $firstAt = ($row['first_viewed_at'] < $userRow['first_viewed_at'])
                        ? $row['first_viewed_at'] : $userRow['first_viewed_at'];
                    $lastAt = ($row['last_viewed_at'] > $userRow['last_viewed_at'])
                        ? $row['last_viewed_at'] : $userRow['last_viewed_at'];
                    $mergeUpdate->execute([$mergedCount, $firstAt, $lastAt, $userRow['id']]);
                    $deleteAnon->execute([$row['id']]);
                }
            }
        } catch (PDOException $e) {
            AppLogger::error('PROGRESS_MIGRATE_FAIL', [
                'error' => $e->getMessage(),
                'client_id' => $clientId,
                'user_id' => $userId
            ]);
        }
    }

    // ---- 内部方法 ----

    /**
     * 更新已有记录的查看时间（30分钟内重复查看时）
     */
    private function updateViewedAt($ownerId, $ownerType, $keyword) {
        $now = app_now();
        if ($ownerType === 'user') {
            $selectSql = "SELECT id FROM user_history
                          WHERE user_id = ? AND owner_type = 'user' AND keyword = ?
                          ORDER BY viewed_at DESC LIMIT 1";
            $selectParams = [$ownerId, $keyword];
        } else {
            $selectSql = "SELECT id FROM user_history
                          WHERE client_id = ? AND owner_type = 'anonymous' AND keyword = ?
                          ORDER BY viewed_at DESC LIMIT 1";
            $selectParams = [$ownerId, $keyword];
        }

        $stmt = $this->pdo->prepare($selectSql);
        $stmt->execute($selectParams);
        $historyId = $stmt->fetchColumn();
        if (!$historyId) {
            return false;
        }

        $stmt = $this->pdo->prepare("UPDATE user_history SET viewed_at = ? WHERE id = ?");
        return $stmt->execute([$now, $historyId]);
    }

    // ---- 学习进度统计方法 ----

    /**
     * 获取已学习的不同概念数量（去重）
     *
     * @param string $ownerId
     * @param string $ownerType
     * @return int
     */
    public function getProgressStats($ownerId, $ownerType = 'anonymous') {
        if ($ownerType === 'user') {
            $sql = "SELECT COUNT(*) as cnt FROM user_progress
                    WHERE owner_type = 'user' AND user_id = ?";
        } else {
            $sql = "SELECT COUNT(*) as cnt FROM user_progress
                    WHERE owner_type = 'anonymous' AND client_id = ?";
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$ownerId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * 获取总浏览次数（含重复）
     *
     * @param string $ownerId
     * @param string $ownerType
     * @return int
     */
    public function getTotalViewCount($ownerId, $ownerType = 'anonymous') {
        if ($ownerType === 'user') {
            $sql = "SELECT COALESCE(SUM(view_count), 0) as cnt FROM user_progress
                    WHERE owner_type = 'user' AND user_id = ?";
        } else {
            $sql = "SELECT COALESCE(SUM(view_count), 0) as cnt FROM user_progress
                    WHERE owner_type = 'anonymous' AND client_id = ?";
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$ownerId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * 获取最近7天每天的学习活跃度（每天的浏览概念数）
     *
     * @param string $ownerId
     * @param string $ownerType
     * @return array [{date, count}]
     */
    public function getWeeklyActivity($ownerId, $ownerType = 'anonymous') {
        $sevenDaysAgo = date('Y-m-d', time() - 604800);
        if ($ownerType === 'user') {
            $sql = "SELECT DATE(viewed_at) as date, COUNT(DISTINCT keyword) as count
                    FROM user_history
                    WHERE user_id = ? AND owner_type = 'user'
                      AND viewed_at >= ?
                    GROUP BY DATE(viewed_at)
                    ORDER BY date";
        } else {
            $sql = "SELECT DATE(viewed_at) as date, COUNT(DISTINCT keyword) as count
                    FROM user_history
                    WHERE client_id = ? AND owner_type = 'anonymous'
                      AND viewed_at >= ?
                    GROUP BY DATE(viewed_at)
                    ORDER BY date";
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$ownerId, $sevenDaysAgo]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
