<?php
/**
 * @file 023_create_user_progress.php
 * @brief 迁移023：创建 user_progress 表，独立保存"学习进度"事实
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 背景：原本 progress.php 直接基于 user_history 表 COUNT(DISTINCT keyword) 等聚合统计学习进度。
 *      用户清空浏览历史后，进度归零——这与"已学过的概念"语义不符。
 *
 * 修复：新增 user_progress 表，每个 (owner, keyword) 一条记录。
 *      - 记录历史 (HistoryRepository::record) 时同步 upsert 进度
 *      - 删除/清空 user_history 不再影响 user_progress
 *      - 进度三大指标 (总概念数 / 总浏览数 / 最近学习) 改读 user_progress
 *      - 仅 weekly_activity 仍来自 user_history（属"近期活动"timeline，清空归零合理）
 *
 *      首次执行时把现有 user_history 数据回填到 user_progress，老用户进度不丢。
 */

return new class() {
    /**
     * 执行迁移
     *
     * @param PDO $pdo
     */
    public function up(PDO $pdo): void {
        // 1. 建表
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS user_progress (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NULL,
                client_id TEXT NULL,
                owner_type TEXT NOT NULL DEFAULT 'anonymous',
                keyword TEXT NOT NULL,
                source TEXT DEFAULT 'node',
                view_count INTEGER NOT NULL DEFAULT 1,
                first_viewed_at DATETIME NOT NULL,
                last_viewed_at DATETIME NOT NULL
            )
        ");

        // 2. 索引（用于按 owner 查询 + 去重 upsert）
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_progress_user
                    ON user_progress(owner_type, user_id, keyword)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_progress_client
                    ON user_progress(owner_type, client_id, keyword)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_progress_last_viewed_user
                    ON user_progress(owner_type, user_id, last_viewed_at)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_user_progress_last_viewed_client
                    ON user_progress(owner_type, client_id, last_viewed_at)");

        // 3. 回填：从 user_history 把现有数据按 (owner, keyword) 去重灌进来
        //    避免重复执行造成重复回填：仅在 user_progress 当前为空时回填。
        $stmt = $pdo->query("SELECT COUNT(*) FROM user_progress");
        $existingCount = (int)$stmt->fetchColumn();
        if ($existingCount > 0) {
            return;
        }

        // 3.1 user 模式
        $pdo->exec("
            INSERT INTO user_progress
                (user_id, client_id, owner_type, keyword, source, view_count, first_viewed_at, last_viewed_at)
            SELECT
                user_id, NULL, 'user', keyword,
                COALESCE(MIN(source), 'node'),
                COUNT(*),
                MIN(viewed_at),
                MAX(viewed_at)
            FROM user_history
            WHERE owner_type = 'user' AND user_id IS NOT NULL
            GROUP BY user_id, keyword
        ");

        // 3.2 anonymous 模式
        $pdo->exec("
            INSERT INTO user_progress
                (user_id, client_id, owner_type, keyword, source, view_count, first_viewed_at, last_viewed_at)
            SELECT
                NULL, client_id, 'anonymous', keyword,
                COALESCE(MIN(source), 'node'),
                COUNT(*),
                MIN(viewed_at),
                MAX(viewed_at)
            FROM user_history
            WHERE owner_type = 'anonymous' AND client_id IS NOT NULL
            GROUP BY client_id, keyword
        ");
    }

    /**
     * 回滚迁移
     *
     * @param PDO $pdo
     */
    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_user_progress_last_viewed_client");
        $pdo->exec("DROP INDEX IF EXISTS idx_user_progress_last_viewed_user");
        $pdo->exec("DROP INDEX IF EXISTS idx_user_progress_client");
        $pdo->exec("DROP INDEX IF EXISTS idx_user_progress_user");
        $pdo->exec("DROP TABLE IF EXISTS user_progress");
    }
};
