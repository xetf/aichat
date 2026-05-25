<?php

/**
 * Phase 4 — 记忆提炼可配 + Embedding 向量检索准备
 *
 * 1. 给 chat_memories 增加向量相关字段：
 *      embedding         BLOB     向量字节流（float32 二进制；可空）
 *      embedding_model   TEXT     生成此向量的模型 ID（用于换模型时识别失效）
 *      embedding_dim     INTEGER  向量维度（OpenAI 1536 / Gemini 768 / bge-m3 1024 ...）
 *      embedding_updated_at TEXT  写入向量的时间
 *
 * 2. 新增设置项：
 *      chat.memory_extractor_max_chars  单次提炼最大字符数（默认 200000，可调到 2000000）
 *      chat.summary_trigger_tokens      摘要触发的 token 数（默认 8000，跟 trigger_messages 取或）
 *      chat.embedding_provider_id       embedding 专用提供商 ID（0 = 关闭向量检索）
 *      chat.embedding_top_k             向量检索注入条数（默认 8）
 *
 * 注意：embedding 列允许 NULL，老记忆自然为空；写入逻辑会忽略未向量化记忆。
 */
return new class() {
    public function up(PDO $pdo): void {
        $columns = $this->existingColumns($pdo, 'chat_memories');

        if (!in_array('embedding', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN embedding BLOB DEFAULT NULL");
        }
        if (!in_array('embedding_model', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN embedding_model TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('embedding_dim', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN embedding_dim INTEGER NOT NULL DEFAULT 0");
        }
        if (!in_array('embedding_updated_at', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN embedding_updated_at TEXT DEFAULT NULL");
        }

        // 新建索引：用于「按 user 找未向量化的条目」批量重算
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_embedding ON chat_memories(user_id, enabled, deleted_at, embedding_model)');

        // 默认设置项
        $insert = $pdo->prepare("INSERT OR IGNORE INTO chat_settings (setting_key, setting_value, value_type) VALUES (:key, :value, :type)");
        foreach ([
            ['chat.memory_extractor_max_chars', '200000', 'integer'],
            ['chat.summary_trigger_tokens', '8000', 'integer'],
            ['chat.embedding_provider_id', '0', 'integer'],
            ['chat.embedding_top_k', '8', 'integer'],
        ] as $setting) {
            $insert->execute([':key' => $setting[0], ':value' => $setting[1], ':type' => $setting[2]]);
        }
    }

    public function down(PDO $pdo): void {
        // SQLite 不支持安全 DROP COLUMN（旧版本）；保留字段，仅删设置和索引
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_memories_user_embedding');
        $del = $pdo->prepare("DELETE FROM chat_settings WHERE setting_key = :key");
        foreach ([
            'chat.memory_extractor_max_chars',
            'chat.summary_trigger_tokens',
            'chat.embedding_provider_id',
            'chat.embedding_top_k',
        ] as $key) {
            $del->execute([':key' => $key]);
        }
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
