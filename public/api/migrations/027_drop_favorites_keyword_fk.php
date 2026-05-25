<?php
/**
 * @file 027_drop_favorites_keyword_fk.php
 * @brief 迁移027：去掉 favorites 表对 concept_nodes(keyword) 的外键约束
 *
 * 背景：
 *   002_create_core_tables.php 中 favorites 表带有
 *     FOREIGN KEY(keyword) REFERENCES concept_nodes(keyword) ON DELETE CASCADE
 *   学习规划里的概念存在 learning_concepts 表（按用户隔离），并不一定有
 *   全局 concept_nodes 记录。在该状态下从移动端学习规划页点击收藏，
 *   插入 favorites 触发 FK 约束失败，导致 500 错误。
 *
 * 设计：
 *   - favorites 不再做强外键关联，仅按 keyword 字符串记录。
 *   - 列表查询使用 LEFT JOIN concept_nodes 取 base_explanation，已自然兼容缺失。
 *   - SQLite 不支持 DROP CONSTRAINT，采用建新表→拷数据→替换的标准方法。
 *
 * 兼容性：
 *   - 保留 003_create_user_system.php 后追加的 user_id / owner_type 列。
 *   - 保留 UNIQUE(owner_id, keyword) 与 idx_favorites_owner_created_at 索引。
 *   - 数据全量迁移；无外键约束后，旧记录与新插入逻辑一致工作。
 */

return new class() {
    public function up(PDO $pdo): void {
        // 仅当 favorites 还存在 keyword 外键时才需要重建
        $fkList = $pdo->query("PRAGMA foreign_key_list(favorites)")->fetchAll(PDO::FETCH_ASSOC);
        $hasKeywordFk = false;
        foreach ($fkList as $fk) {
            if (($fk['from'] ?? '') === 'keyword' && ($fk['table'] ?? '') === 'concept_nodes') {
                $hasKeywordFk = true;
                break;
            }
        }
        if (!$hasKeywordFk) {
            return; // 已无 FK，无需操作（幂等）
        }

        // 取现有列名（迁移 003 可能已追加 user_id / owner_type）
        $columns = $pdo->query("PRAGMA table_info(favorites)")->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');
        $hasUserId = in_array('user_id', $columnNames, true);
        $hasOwnerType = in_array('owner_type', $columnNames, true);

        // 注意：MigrationRunner.executeMigration 已经在外层 beginTransaction，
        // 此处不再嵌套事务；PRAGMA foreign_keys 在事务中也不允许改动。
        // SQLite 行为：新表 favorites 不带 FK，INSERT 进新表不会触发 FK 校验，
        // 因此即使旧表中存在 concept_nodes 不存在的 keyword，迁移亦可成功完成。

        // 1. 先把旧表改名
        $pdo->exec("ALTER TABLE favorites RENAME TO favorites_old_fk");

        // 2. 用同结构（含 003 追加的列）但去掉 FK 重建
        $createSql = "CREATE TABLE favorites (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            owner_id TEXT NOT NULL,
            keyword TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP";
        if ($hasUserId) {
            $createSql .= ",\n            user_id INTEGER";
        }
        if ($hasOwnerType) {
            $createSql .= ",\n            owner_type TEXT DEFAULT 'client'";
        }
        $createSql .= ",\n            UNIQUE(owner_id, keyword)\n        )";
        $pdo->exec($createSql);

        // 3. 数据迁移（按可用列动态拼接 SELECT/INSERT 列表）
        $copyCols = ['id', 'owner_id', 'keyword', 'created_at'];
        if ($hasUserId)   $copyCols[] = 'user_id';
        if ($hasOwnerType) $copyCols[] = 'owner_type';
        $colList = implode(', ', $copyCols);
        $pdo->exec("INSERT INTO favorites ($colList) SELECT $colList FROM favorites_old_fk");

        // 4. 删除旧表（一并丢弃旧索引）
        $pdo->exec("DROP TABLE favorites_old_fk");

        // 5. 重建索引
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_favorites_owner_created_at
                    ON favorites(owner_id, created_at DESC)");
    }

    public function down(PDO $pdo): void {
        // 不可逆：重新加 FK 需要再做一次表重建，且当前数据可能已包含
        // 学习路径概念（concept_nodes 中不存在），重建会因 FK 校验失败。
        // 因此保留 no-op，等价于"约束放宽不可回退"。
    }
};
