<?php
/**
 * @file 016_add_graph_show_all_setting.php
 * @brief 新增系统配置项：概念图谱可见性控制
 *
 *   key:   content.graph_show_all
 *   value: '0'（默认 false，仅显示当前用户探索过的概念之间的关系——与星图按 user 隔离的语义对齐）
 *          '1'（true，显示全库所有已发布关系，作为"全局知识地图"）
 *
 *   独立于 content.show_all_concepts（星图开关），让两个视图可独立控制
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->prepare(
            "INSERT OR IGNORE INTO system_settings (setting_key, setting_value, value_type) VALUES (?, ?, ?)"
        )->execute(['content.graph_show_all', '0', 'boolean']);
    }

    public function down(PDO $pdo): void {
        $pdo->prepare(
            "DELETE FROM system_settings WHERE setting_key = ?"
        )->execute(['content.graph_show_all']);
    }
};
