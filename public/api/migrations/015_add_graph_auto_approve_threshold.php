<?php
/**
 * @file 015_add_graph_auto_approve_threshold.php
 * @brief 新增 system_settings 项：AI 关系自动审批阈值
 *
 *   key:   content.graph_auto_approve_threshold
 *   value: 字符串浮点 "0.9"（confidence ≥ 0.9 时 AI 生成的关系直接入库为 published；
 *          低于阈值仍为 pending_review）
 *
 *   配合 content.auto_publish_ai_relations（boolean，全局一刀切开关）：
 *     - auto_publish=true → 所有 AI 关系都 published（旧行为，向后兼容）
 *     - auto_publish=false（默认）+ threshold 生效 → 仅高置信度自动审批
 *
 *   阈值=1.0 时等同于禁用自动审批（任何 confidence 都不到）
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->prepare(
            "INSERT OR IGNORE INTO system_settings (setting_key, setting_value, value_type) VALUES (?, ?, ?)"
        )->execute(['content.graph_auto_approve_threshold', '0.9', 'string']);
    }

    public function down(PDO $pdo): void {
        $pdo->prepare(
            "DELETE FROM system_settings WHERE setting_key = ?"
        )->execute(['content.graph_auto_approve_threshold']);
    }
};
