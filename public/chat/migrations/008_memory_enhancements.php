<?php

/**
 * 记忆增强：为 chat_memories 添加分类 / 权重 / 来源标记 / token 估算字段，
 * 并新增 chat.memory_provider_id 设置（用于「记忆与摘要专用提供商」）。
 *
 * 字段说明：
 *   category  TEXT    分类标签（人 / 项目 / 偏好 / 事实 / 其他），由用户或 AI 提炼时给出
 *   weight    INTEGER 0-10，0 = 普通；越大越优先注入。用户手动置顶用
 *   origin    TEXT    来源标记（manual / auto:conv-123 / import:filename.md / extract:conv-123）
 *   tokens    INTEGER 粗略 token 估算（content 长度 / 4），方便注入时算预算
 */
return new class() {
    public function up(PDO $pdo): void {
        $columns = $this->existingColumns($pdo, 'chat_memories');

        if (!in_array('category', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN category TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('weight', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN weight INTEGER NOT NULL DEFAULT 0");
        }
        if (!in_array('origin', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN origin TEXT NOT NULL DEFAULT ''");
            // 兼容：旧 source 字段值搬到 origin（如果存在）
            try {
                $pdo->exec("UPDATE chat_memories SET origin = COALESCE(NULLIF(source, ''), 'manual') WHERE origin = ''");
            } catch (Throwable $e) {
                // source 列可能不存在或迁移失败，忽略
            }
        }
        if (!in_array('tokens', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN tokens INTEGER NOT NULL DEFAULT 0");
            // 给已有数据估算一下
            try {
                $pdo->exec("UPDATE chat_memories SET tokens = MAX(1, CAST(LENGTH(content) / 4 AS INTEGER)) WHERE tokens = 0");
            } catch (Throwable $e) {}
        }

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_weight ON chat_memories(user_id, enabled, deleted_at, weight, updated_at)');

        // 新增设置：记忆与摘要专用提供商 ID（0 = 跟主默认提供商一致）
        $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        $insert->execute([':key' => 'chat.memory_provider_id', ':value' => '0', ':type' => 'integer']);
    }

    public function down(PDO $pdo): void {
        // SQLite 不支持 DROP COLUMN（旧版本），使用最简策略：保留字段，只清掉设置项。
        $pdo->exec("DELETE FROM chat_settings WHERE setting_key = 'chat.memory_provider_id'");
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_memories_user_weight');
    }

    private function existingColumns(PDO $pdo, string $table): array {
        $cols = [];
        try {
            $stmt = $pdo->query("PRAGMA table_info({$table})");
            foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
                $cols[] = (string)($row['name'] ?? '');
            }
        } catch (Throwable $e) {}
        return $cols;
    }
};
