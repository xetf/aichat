<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_messages_user_role_updated ON chat_messages(user_id, role, deleted_at, updated_at, id)');
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_messages_user_role_updated');
    }
};
