<?php

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_concepts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                path_id INTEGER NOT NULL,
                item_id INTEGER NOT NULL,
                keyword TEXT NOT NULL,
                base_explanation TEXT NOT NULL,
                deep_explanation TEXT DEFAULT '',
                context_json TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(user_id, path_id, item_id),
                FOREIGN KEY(path_id) REFERENCES learning_paths(id) ON DELETE CASCADE,
                FOREIGN KEY(item_id) REFERENCES learning_path_items(id) ON DELETE CASCADE,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_qna_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                learning_concept_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                path_id INTEGER NOT NULL,
                item_id INTEGER NOT NULL,
                role TEXT NOT NULL,
                content TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(learning_concept_id) REFERENCES learning_concepts(id) ON DELETE CASCADE,
                FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
            )
        ");

        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_learning_concepts_user_path ON learning_concepts(user_id, path_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_learning_concepts_item ON learning_concepts(item_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_learning_qna_concept ON learning_qna_logs(learning_concept_id, id)");
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS learning_qna_logs");
        $pdo->exec("DROP TABLE IF EXISTS learning_concepts");
    }
};
