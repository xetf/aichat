<?php
/**
 * @file 009_add_heartbeat_and_discoveries.php
 * @brief 二期迁移：用户在线心跳 + 词条溯源（第一发现者）
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("ALTER TABLE users ADD COLUMN last_heartbeat_at DATETIME");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS concept_discoveries (
                keyword TEXT PRIMARY KEY,
                discoverer_id INTEGER NOT NULL,
                discovered_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                trigger_keyword TEXT,
                FOREIGN KEY (keyword) REFERENCES concept_nodes(keyword) ON DELETE CASCADE,
                FOREIGN KEY (discoverer_id) REFERENCES users(id)
            )
        ");

        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_discoveries_user ON concept_discoveries(discoverer_id)");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP INDEX IF EXISTS idx_discoveries_user");
        $pdo->exec("DROP TABLE IF EXISTS concept_discoveries");
    }
};
