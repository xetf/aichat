<?php

return new class() {
    public function up(PDO $pdo): void {
        $columns = $pdo->query("PRAGMA table_info(learning_paths)")->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($columns, 'name');

        if (!in_array('path_type', $names, true)) {
            $pdo->exec("ALTER TABLE learning_paths ADD COLUMN path_type TEXT NOT NULL DEFAULT 'standard'");
        }

        if (!in_array('parent_path_id', $names, true)) {
            $pdo->exec("ALTER TABLE learning_paths ADD COLUMN parent_path_id INTEGER DEFAULT NULL");
        }

        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lp_type_parent ON learning_paths(path_type, parent_path_id)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lp_parent ON learning_paths(parent_path_id)");
    }

    public function down(PDO $pdo): void {
    }
};
