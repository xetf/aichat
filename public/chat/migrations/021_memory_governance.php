<?php

return new class() {
    public function up(PDO $pdo): void {
        $columns = $this->columns($pdo, 'chat_memories');
        if (!in_array('subject_key', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN subject_key TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('stale_policy', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN stale_policy TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('observed_at', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN observed_at TEXT DEFAULT NULL");
        }
        if (!in_array('superseded_by_id', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN superseded_by_id INTEGER NOT NULL DEFAULT 0");
        }
        if (!in_array('superseded_at', $columns, true)) {
            $pdo->exec("ALTER TABLE chat_memories ADD COLUMN superseded_at TEXT DEFAULT NULL");
        }

        $pdo->exec("UPDATE chat_memories
            SET stale_policy = CASE
                WHEN memory_type = 'temporary_state' THEN COALESCE(NULLIF(stale_policy, ''), 'ttl_24h')
                ELSE COALESCE(NULLIF(stale_policy, ''), 'stable')
            END
            WHERE stale_policy = ''");
        $pdo->exec("UPDATE chat_memories
            SET observed_at = COALESCE(NULLIF(observed_at, ''), NULLIF(created_at, ''), updated_at)
            WHERE observed_at IS NULL OR observed_at = ''");
        $pdo->exec("UPDATE chat_memories
            SET subject_key = CASE
                WHEN content LIKE '%心情%' OR content LIKE '%情绪%' OR content LIKE '%难过%' OR content LIKE '%开心%' OR content LIKE '%焦虑%' OR content LIKE '%累%' THEN 'mood'
                WHEN content LIKE '%在路上%' OR content LIKE '%在家%' OR content LIKE '%在学校%' OR content LIKE '%在公司%' OR content LIKE '%位置%' OR content LIKE '%地点%' THEN 'location'
                WHEN content LIKE '%有空%' OR content LIKE '%没空%' OR content LIKE '%很忙%' OR content LIKE '%不方便%' OR content LIKE '%方便%' THEN 'availability'
                WHEN content LIKE '%正在%' OR content LIKE '%现在%' OR content LIKE '%刚才%' OR content LIKE '%马上%' OR content LIKE '%上课%' OR content LIKE '%下课%' OR content LIKE '%开会%' THEN 'current_activity'
                WHEN content LIKE '%考试%' OR content LIKE '%面试%' OR content LIKE '%预约%' OR content LIKE '%日程%' OR content LIKE '%计划%' THEN 'schedule'
                WHEN memory_type = 'preference' AND (content LIKE '%回答%' OR content LIKE '%回复%' OR content LIKE '%简洁%' OR content LIKE '%详细%' OR content LIKE '%中文%' OR content LIKE '%英文%' OR content LIKE '%风格%') THEN 'preference.answer_style'
                ELSE subject_key
            END
            WHERE subject_key = ''");

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_subject ON chat_memories(user_id, enabled, deleted_at, subject_key, superseded_by_id, updated_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_chat_memories_user_governed_context ON chat_memories(user_id, enabled, deleted_at, superseded_by_id, confidence, expires_at, updated_at)');
    }

    public function down(PDO $pdo): void {
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_memories_user_governed_context');
        $pdo->exec('DROP INDEX IF EXISTS idx_chat_memories_user_subject');
    }

    private function columns(PDO $pdo, string $table): array {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        $columns = [];
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $columns[] = (string)$row['name'];
        }
        return $columns;
    }
};
