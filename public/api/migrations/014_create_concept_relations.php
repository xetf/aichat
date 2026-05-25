<?php
/**
 * @file 014_create_concept_relations.php
 * @brief 迁移014：创建概念关系体系
 *
 * 新增内容：
 * 1. concept_relations         - 概念之间的关系（有向/无向），支持 branches 之外的 AI 语义关系
 * 2. concept_relation_types    - 关系类型字典（可配置，10 条默认种子）
 * 3. concept_relation_jobs     - AI 批处理任务记录
 * 4. system_settings 新增 3 项默认值：
 *    - content.auto_publish_ai_relations        (默认 false)
 *    - content.graph_max_relations_per_concept  (默认 10)
 *    - content.graph_min_confidence             (默认 0.5)
 *
 * 对应 SPEC：GRAPH_VIEW_SPEC.md §二、§三
 */

return new class() {
    /**
     * 执行迁移
     */
    public function up(PDO $pdo): void {
        // ============================================================
        // 1. 概念关系主表
        // ============================================================
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS concept_relations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source_keyword TEXT NOT NULL,
                target_keyword TEXT NOT NULL,
                relation_type TEXT NOT NULL,
                description TEXT,
                confidence REAL DEFAULT 0.8,
                source TEXT NOT NULL DEFAULT 'ai',
                status TEXT NOT NULL DEFAULT 'pending_review',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                created_by INTEGER,
                reviewed_by INTEGER,
                reviewed_at DATETIME,
                UNIQUE(source_keyword, target_keyword, relation_type),
                FOREIGN KEY(source_keyword) REFERENCES concept_nodes(keyword) ON DELETE CASCADE,
                FOREIGN KEY(target_keyword) REFERENCES concept_nodes(keyword) ON DELETE CASCADE
            )
        ");

        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_concept_relations_source
            ON concept_relations(source_keyword, status)
        ");
        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_concept_relations_target
            ON concept_relations(target_keyword, status)
        ");
        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_concept_relations_status
            ON concept_relations(status, created_at DESC)
        ");

        // ============================================================
        // 2. 关系类型字典表
        // ============================================================
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS concept_relation_types (
                type_key TEXT PRIMARY KEY,
                label TEXT NOT NULL,
                description TEXT,
                is_directed INTEGER NOT NULL DEFAULT 1,
                color TEXT NOT NULL DEFAULT '#999999',
                line_style TEXT NOT NULL DEFAULT 'solid',
                sort_order INTEGER NOT NULL DEFAULT 0,
                enabled INTEGER NOT NULL DEFAULT 1,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // ============================================================
        // 3. AI 批处理任务记录表
        // ============================================================
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS concept_relation_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                target_keyword TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                error_message TEXT,
                relations_count INTEGER DEFAULT 0,
                relations_saved INTEGER DEFAULT 0,
                triggered_by INTEGER,
                triggered_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                finished_at DATETIME
            )
        ");
        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_concept_relation_jobs_keyword_finished
            ON concept_relation_jobs(target_keyword, finished_at DESC)
        ");

        // ============================================================
        // 4. 种子数据：10 个默认关系类型
        //    字段顺序：type_key, label, description, is_directed, color, line_style, sort_order
        // ============================================================
        $types = [
            ['is_a',         '是一种',   '下位类（A 属于 B 的一类）',                                        1, '#9ca3af', 'solid',   10],
            ['part_of',      '构成部分', 'A 是 B 的组成要素',                                                1, '#9ca3af', 'dashed',  20],
            ['evolves_to',   '发展为',   'A 在历史/逻辑演进中发展为 B',                                      1, '#3b82f6', 'solid',   30],
            ['derives_from', '源于',     'A 在思想渊源上来自 B',                                             1, '#8b5cf6', 'dashed',  40],
            ['causes',       '导致',     'A 作为原因引发 B',                                                 1, '#ef4444', 'solid',   50],
            ['opposite',     '对立',     'A 与 B 构成矛盾/对立（无方向，入库按字典序规整）',                  0, '#dc2626', 'solid',   60],
            ['critiques',    '批判',     'A 对 B 进行批判/扬弃',                                             1, '#f97316', 'solid',   70],
            ['prerequisite', '前置',     'B 是理解 A 的必要基础（读作 A 需要 B）',                           1, '#10b981', 'dashed',  80],
            ['applies_to',   '应用于',   'A 作为方法被应用到 B 的领域',                                      1, '#eab308', 'solid',   90],
            ['related',      '一般相关', '兜底类；存在关联但不属于以上精确类型，AI 使用时需慎重（无方向）',   0, '#d1d5db', 'dotted', 100],
        ];
        $stmt = $pdo->prepare("
            INSERT OR IGNORE INTO concept_relation_types
                (type_key, label, description, is_directed, color, line_style, sort_order, enabled)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1)
        ");
        foreach ($types as $t) {
            $stmt->execute($t);
        }

        // ============================================================
        // 5. 种子数据：3 个系统设置默认值
        // ============================================================
        $settings = [
            ['content.auto_publish_ai_relations',       '0',   'boolean'],
            ['content.graph_max_relations_per_concept', '10',  'integer'],
            ['content.graph_min_confidence',            '0.5', 'string'],
        ];
        $stmt = $pdo->prepare(
            "INSERT OR IGNORE INTO system_settings (setting_key, setting_value, value_type)
             VALUES (?, ?, ?)"
        );
        foreach ($settings as $s) {
            $stmt->execute($s);
        }
    }

    /**
     * 回滚迁移（清理本次新增的所有内容）
     */
    public function down(PDO $pdo): void {
        // 回滚设置项
        $keysToRemove = [
            'content.auto_publish_ai_relations',
            'content.graph_max_relations_per_concept',
            'content.graph_min_confidence',
        ];
        $stmt = $pdo->prepare("DELETE FROM system_settings WHERE setting_key = ?");
        foreach ($keysToRemove as $k) {
            $stmt->execute([$k]);
        }

        // 回滚表与索引
        $pdo->exec("DROP INDEX IF EXISTS idx_concept_relation_jobs_keyword_finished");
        $pdo->exec("DROP TABLE IF EXISTS concept_relation_jobs");

        $pdo->exec("DROP TABLE IF EXISTS concept_relation_types");

        $pdo->exec("DROP INDEX IF EXISTS idx_concept_relations_status");
        $pdo->exec("DROP INDEX IF EXISTS idx_concept_relations_target");
        $pdo->exec("DROP INDEX IF EXISTS idx_concept_relations_source");
        $pdo->exec("DROP TABLE IF EXISTS concept_relations");
    }
};
