<?php

return new class() {
    public function up(PDO $pdo): void {
        $now = app_now();
        $stmt = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type, updated_at) VALUES (:key, :value, :type, :updated_at)");
        $stmt->execute([
            ':key' => 'chat.image_tool_edit_provider_mode',
            ':value' => 'generate',
            ':type' => 'string',
            ':updated_at' => $now,
        ]);

        $pdo->exec("UPDATE chat_settings
            SET setting_value = 'generate', updated_at = " . $pdo->quote($now) . "
            WHERE setting_key = 'chat.image_tool_edit_provider_mode'
              AND setting_value = 'provider'
              AND COALESCE((
                  SELECT CAST(setting_value AS INTEGER)
                  FROM chat_settings
                  WHERE setting_key = 'chat.image_tool_edit_provider_id'
                  LIMIT 1
              ), 0) <= 0");
    }

    public function down(PDO $pdo): void {
    }
};
