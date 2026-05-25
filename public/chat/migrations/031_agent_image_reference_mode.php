<?php

return new class() {
    public function up(PDO $pdo): void {
        $now = app_now();
        $stmt = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type, updated_at) VALUES (:key, :value, :type, :updated_at)");
        $stmt->execute([
            ':key' => 'chat.image_tool_edit_provider_mode',
            ':value' => 'provider',
            ':type' => 'string',
            ':updated_at' => $now,
        ]);
    }

    public function down(PDO $pdo): void {
    }
};
