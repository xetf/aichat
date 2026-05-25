<?php
/**
 * @file 026_add_reasoning_support.php
 * @brief 迁移026：为推理（深度思考）能力增加列
 *
 * 设计：
 *   - ai_providers.reasoning_effort TEXT NOT NULL DEFAULT ''
 *       含义：
 *         - ''        未设置（前端开关默认关，可手动开启；开启时不向 API 注入字段）
 *         - 'none'    明确标记为非推理模型（前端开关 disabled 灰色）
 *         - 'low'/'medium'/'high'/'xhigh'/'max'/<自定义>
 *           开关开启时作为 reasoning_effort 注入大模型请求 body
 *   - qna_logs.reasoning_content TEXT NOT NULL DEFAULT ''
 *   - learning_qna_logs.reasoning_content TEXT NOT NULL DEFAULT ''
 *       仅 assistant 行使用；用户消息保持空。
 */

return new class() {
    public function up(PDO $pdo): void {
        $this->addColumnIfMissing($pdo, 'ai_providers', 'reasoning_effort',
            "ALTER TABLE ai_providers ADD COLUMN reasoning_effort TEXT NOT NULL DEFAULT ''"
        );

        $this->addColumnIfMissing($pdo, 'qna_logs', 'reasoning_content',
            "ALTER TABLE qna_logs ADD COLUMN reasoning_content TEXT NOT NULL DEFAULT ''"
        );

        $this->addColumnIfMissing($pdo, 'learning_qna_logs', 'reasoning_content',
            "ALTER TABLE learning_qna_logs ADD COLUMN reasoning_content TEXT NOT NULL DEFAULT ''"
        );
    }

    public function down(PDO $pdo): void {
        // SQLite 不支持 DROP COLUMN，留作 no-op
    }

    private function addColumnIfMissing(PDO $pdo, string $table, string $column, string $alterSql): void {
        $columns = $pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($columns, 'name');
        if (!in_array($column, $names, true)) {
            $pdo->exec($alterSql);
        }
    }
};
