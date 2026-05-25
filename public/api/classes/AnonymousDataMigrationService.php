<?php
/**
 * @file AnonymousDataMigrationService.php
 * @brief 匿名数据迁移服务 - 将 client_id 下的数据绑定到已登录用户
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 职责：
 * 1. 迁移收藏 (favorites)
 * 2. 迁移浏览历史 (user_history)
 * 3. 迁移笔记 (user_notes)
 * 4. 迁移学习进度 (user_progress) —— 同 keyword 已存在用户行时合并
 * 5. 写入 user_identity_links 关联记录
 * 6. 保证幂等（重复执行不产生脏数据）
 *
 * 使用方式：
 * $service = new AnonymousDataMigrationService($pdo);
 * $result = $service->migrate($userId, $clientId);
 */

class AnonymousDataMigrationService {
    /** @var PDO */
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * 执行完整的匿名数据迁移
     *
     * @param int    $userId   目标用户 ID
     * @param string $clientId 来源匿名客户端 ID
     * @return array ['migrated'=>bool, 'details'=>['favorites'=>int, ...]]
     */
    public function migrate(int $userId, string $clientId): array {
        // 幂等保护：检查是否已关联过
        if ($this->isAlreadyLinked($userId, $clientId)) {
            return [
                'migrated' => false,
                'reason'   => 'already_linked',
            ];
        }

        $details = [
            'favorites' => $this->migrateFavorites($userId, $clientId),
            'history'   => $this->migrateHistory($userId, $clientId),
            'notes'     => $this->migrateNotes($userId, $clientId),
            'progress'  => $this->migrateProgress($userId, $clientId),
        ];

        // 记录关联（无论是否有数据迁移，都标记为已关联）
        $this->recordLink($userId, $clientId);

        $totalCount = array_sum(array_filter($details));

        AppLogger::info('ANONYMOUS_DATA_MIGRATED', [
            'user_id'      => $userId,
            'client_id'    => $clientId,
            'total_migrated' => $totalCount,
            'details'       => $details,
        ]);

        return [
            'migrated' => true,
            'total'    => $totalCount,
            'details'  => $details,
        ];
    }

    /**
     * 检查是否已关联过该 client_id
     */
    private function isAlreadyLinked(int $userId, string $clientId): bool {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM user_identity_links WHERE user_id = :uid AND client_id = :cid LIMIT 1"
        );
        $stmt->execute([':uid' => $userId, ':cid' => $clientId]);
        return $stmt->fetch() !== false;
    }

    /**
     * 写入身份关联记录
     */
    private function recordLink(int $userId, string $clientId): void {
        $stmt = $this->pdo->prepare(
            "INSERT OR IGNORE INTO user_identity_links (user_id, client_id) VALUES (:uid, :cid)"
        );
        $stmt->execute([':uid' => $userId, ':cid' => $clientId]);
    }

    /**
     * 迁移收藏数据
     *
     * 规则：owner_id=client_id 且 owner_type='client' 的记录 → 绑定到 user_id
     */
    private function migrateFavorites(int $userId, string $clientId): int {
        // 查询待迁移的收藏
        $stmt = $this->pdo->prepare("
            SELECT keyword FROM favorites
            WHERE owner_id = :cid AND (owner_type IS NULL OR owner_type = 'client') AND user_id IS NULL
        ");
        $stmt->execute([':cid' => $clientId]);
        $keywords = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($keywords)) {
            return 0;
        }

        $count = 0;
        $updateStmt = $this->pdo->prepare("
            UPDATE favorites SET user_id = :uid, owner_type = 'user'
            WHERE owner_id = :cid AND keyword = :keyword
              AND (owner_type IS NULL OR owner_type = 'client')
              AND user_id IS NULL
        ");

        foreach ($keywords as $keyword) {
            $updateStmt->execute([
                ':uid'     => $userId,
                ':cid'     => $clientId,
                ':keyword' => $keyword,
            ]);
            if ($updateStmt->rowCount() > 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 迁移浏览历史
     */
    private function migrateHistory(int $userId, string $clientId): int {
        return $this->migrateGenericTable(
            'user_history', $userId, $clientId
        );
    }

    /**
     * 迁移笔记
     */
    private function migrateNotes(int $userId, string $clientId): int {
        return $this->migrateGenericTable(
            'user_notes', $userId, $clientId
        );
    }

    /**
     * 迁移学习进度（user_progress 表）。
     *
     * 区别于其他表的"简单 UPDATE 改归属"——同 keyword 在 user 与 anonymous 同时存在时
     * 必须合并：view_count 累加、first/last 时间取极值，再删除旧匿名行。
     *
     * @return int 实际处理的行数（升级 + 合并后删除）
     */
    private function migrateProgress(int $userId, string $clientId): int {
        // 兼容尚未跑 023 迁移的环境
        $check = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='user_progress'");
        if (!$check || !$check->fetch()) {
            return 0;
        }

        $stmt = $this->pdo->prepare(
            "SELECT id, keyword, view_count, first_viewed_at, last_viewed_at
             FROM user_progress
             WHERE owner_type = 'anonymous' AND client_id = :cid"
        );
        $stmt->execute([':cid' => $clientId]);
        $anonRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($anonRows)) {
            return 0;
        }

        $selectUser = $this->pdo->prepare(
            "SELECT id, view_count, first_viewed_at, last_viewed_at
             FROM user_progress
             WHERE owner_type = 'user' AND user_id = :uid AND keyword = :kw"
        );
        $promote = $this->pdo->prepare(
            "UPDATE user_progress
             SET user_id = :uid, client_id = NULL, owner_type = 'user'
             WHERE id = :id"
        );
        $mergeUpdate = $this->pdo->prepare(
            "UPDATE user_progress
             SET view_count = :vc, first_viewed_at = :fa, last_viewed_at = :la
             WHERE id = :id"
        );
        $deleteAnon = $this->pdo->prepare("DELETE FROM user_progress WHERE id = :id");

        $count = 0;
        foreach ($anonRows as $row) {
            $selectUser->execute([':uid' => $userId, ':kw' => $row['keyword']]);
            $userRow = $selectUser->fetch(PDO::FETCH_ASSOC);
            if (!$userRow) {
                $promote->execute([':uid' => $userId, ':id' => $row['id']]);
            } else {
                $mergedCount = (int)$userRow['view_count'] + (int)$row['view_count'];
                $firstAt = ($row['first_viewed_at'] < $userRow['first_viewed_at'])
                    ? $row['first_viewed_at'] : $userRow['first_viewed_at'];
                $lastAt = ($row['last_viewed_at'] > $userRow['last_viewed_at'])
                    ? $row['last_viewed_at'] : $userRow['last_viewed_at'];
                $mergeUpdate->execute([
                    ':vc' => $mergedCount, ':fa' => $firstAt, ':la' => $lastAt,
                    ':id' => $userRow['id']
                ]);
                $deleteAnon->execute([':id' => $row['id']]);
            }
            $count++;
        }
        return $count;
    }

    /**
     * 通用表迁移：将 client_id 匹配且 user_id 为空的行更新为目标用户
     * 同时更新 owner_type 为 'user'
     *
     * @param string $tableName 表名
     * @return int 迁移的行数
     */
    private function migrateGenericTable(string $tableName, int $userId, string $clientId): int {
        // 检查表是否有 owner_type 字段（兼容性处理）
        $columns = $this->pdo->query("PRAGMA table_info({$tableName})")->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');
        $hasOwnerType = in_array('owner_type', $columnNames, true);

        if ($hasOwnerType) {
            $stmt = $this->pdo->prepare("
                UPDATE {$tableName} SET user_id = :uid, owner_type = 'user'
                WHERE client_id = :cid AND (user_id IS NULL OR user_id = 0)
                  AND (owner_type IS NULL OR owner_type = 'anonymous')
            ");
        } else {
            $stmt = $this->pdo->prepare("
                UPDATE {$tableName} SET user_id = :uid
                WHERE client_id = :cid AND (user_id IS NULL OR user_id = 0)
            ");
        }

        $stmt->execute([':uid' => $userId, ':cid' => $clientId]);
        return $stmt->rowCount();
    }
}
