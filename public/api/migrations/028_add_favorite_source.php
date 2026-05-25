<?php
/**
 * @file 028_add_favorite_source.php
 * @brief 迁移028：favorites 表增加来源区分（首页/学习规划）
 *
 * 设计：
 *   - source_type TEXT NOT NULL DEFAULT 'home'
 *       'home'           → 首页深度解析收藏（默认）
 *       'learning_path'  → 学习规划里的概念收藏
 *   - path_id  INTEGER NULL  仅 source_type='learning_path' 时填充
 *   - item_id  INTEGER NULL  同上
 *   - UNIQUE 约束改为 (owner_id, keyword, source_type)
 *     允许同一概念被首页与学习规划各收藏一次。
 *
 * 实现：SQLite 不支持 ALTER TABLE 修改 UNIQUE 约束，必须重建表。
 *   1. ALTER TABLE favorites RENAME TO favorites_old_src
 *   2. 用新结构创建 favorites
 *   3. 数据迁移（旧记录 source_type 默认 'home'）
 *   4. DROP 旧表，重建索引
 *
 * 兼容性：
 *   - 旧记录全部回填 source_type='home'，不会丢任何收藏。
 *   - 已无 keyword FK（迁移 027 已去除），重建时无 FK 阻塞。
 *   - 保留 003 追加的 user_id / owner_type 列。
 */

return new class() {
    public function up(PDO $pdo): void {
        // 幂等：已有 source_type 列则跳过
        $columns = $pdo->query("PRAGMA table_info(favorites)")->fetchAll(PDO::FETCH_ASSOC);
        $columnNames = array_column($columns, 'name');
        if (in_array('source_type', $columnNames, true)) {
            return;
        }

        $hasUserId = in_array('user_id', $columnNames, true);
        $hasOwnerType = in_array('owner_type', $columnNames, true);

        // 注意：MigrationRunner 已在外层包裹事务，此处不再嵌套。

        // 1. 旧表改名
        $pdo->exec("ALTER TABLE favorites RENAME TO favorites_old_src");

        // 2. 新建 favorites（去除旧 UNIQUE(owner_id, keyword)，改成三元组 UNIQUE）
        $createSql = "CREATE TABLE favorites (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            owner_id TEXT NOT NULL,
            keyword TEXT NOT NULL,
            source_type TEXT NOT NULL DEFAULT 'home',
            path_id INTEGER NULL,
            item_id INTEGER NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP";
        if ($hasUserId) {
            $createSql .= ",\n            user_id INTEGER";
        }
        if ($hasOwnerType) {
            $createSql .= ",\n            owner_type TEXT DEFAULT 'client'";
        }
        $createSql .= ",\n            UNIQUE(owner_id, keyword, source_type)\n        )";
        $pdo->exec($createSql);

        // 3. 数据迁移：旧表无 source_type，全部默认 'home'
        $copyCols = ['id', 'owner_id', 'keyword', 'created_at'];
        if ($hasUserId)    $copyCols[] = 'user_id';
        if ($hasOwnerType) $copyCols[] = 'owner_type';
        $colList = implode(', ', $copyCols);
        $pdo->exec(
            "INSERT INTO favorites ($colList, source_type)
             SELECT $colList, 'home' FROM favorites_old_src"
        );

        // 4. 删除旧表 + 重建索引
        $pdo->exec("DROP TABLE favorites_old_src");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_favorites_owner_created_at
                    ON favorites(owner_id, created_at DESC)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_favorites_owner_source
                    ON favorites(owner_id, source_type)");
    }

    public function down(PDO $pdo): void {
        // 不可逆：source_type='learning_path' 的记录在旧 UNIQUE(owner_id, keyword)
        // 下可能与 'home' 行冲突，回滚会丢数据。保留 no-op。
    }
};
