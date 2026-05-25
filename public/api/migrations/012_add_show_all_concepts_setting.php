<?php
/**
 * @file 012_add_show_all_concepts_setting.php
 * @brief 新增系统配置项：星图概念可见性控制
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->prepare(
            "INSERT OR IGNORE INTO system_settings (setting_key, setting_value, value_type) VALUES (?, ?, ?)"
        )->execute(['content.show_all_concepts', '0', 'boolean']);
    }

    public function down(PDO $pdo): void {
        $pdo->prepare(
            "DELETE FROM system_settings WHERE setting_key = ?"
        )->execute(['content.show_all_concepts']);
    }
};
