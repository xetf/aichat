<?php

require_once __DIR__ . '/../bootstrap.php';

class LearningConceptRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureTables();
    }

    public function getContext(int $pathId, int $itemId, int $userId): ?array {
        $stmt = $this->pdo->prepare(
            "SELECT lp.id AS path_id, lp.title, lp.goal, lp.estimated_time, lp.owner_id, lp.created_at,
                    lpi.id AS item_id, lpi.order_index, lpi.keyword, lpi.reason
             FROM learning_paths lp
             INNER JOIN learning_path_items lpi ON lpi.path_id = lp.id
             WHERE lp.id = :path_id AND lp.owner_id = :user_id AND lp.owner_type = 'user' AND lpi.id = :item_id
             LIMIT 1"
        );
        $stmt->execute([
            ':path_id' => $pathId,
            ':user_id' => $userId,
            ':item_id' => $itemId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $itemsStmt = $this->pdo->prepare(
            "SELECT id, order_index, keyword, reason FROM learning_path_items WHERE path_id = :path_id ORDER BY order_index ASC"
        );
        $itemsStmt->execute([':path_id' => $pathId]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        $currentIndex = -1;
        foreach ($items as $i => $item) {
            if ((int)$item['id'] === $itemId) {
                $currentIndex = $i;
                break;
            }
        }

        return [
            'path' => [
                'id' => (int)$row['path_id'],
                'title' => $row['title'],
                'goal' => $row['goal'],
                'estimated_time' => $row['estimated_time'],
                'created_at' => $row['created_at'],
            ],
            'item' => [
                'id' => (int)$row['item_id'],
                'order_index' => (int)$row['order_index'],
                'keyword' => $row['keyword'],
                'reason' => $row['reason'],
            ],
            'items' => array_map(function ($item) {
                return [
                    'id' => (int)$item['id'],
                    'order_index' => (int)$item['order_index'],
                    'keyword' => $item['keyword'],
                    'reason' => $item['reason'],
                ];
            }, $items),
            'previous' => $currentIndex > 0 ? $items[$currentIndex - 1] : null,
            'next' => ($currentIndex >= 0 && $currentIndex < count($items) - 1) ? $items[$currentIndex + 1] : null,
        ];
    }

    public function findByItem(int $pathId, int $itemId, int $userId): ?array {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM learning_concepts WHERE user_id = :user_id AND path_id = :path_id AND item_id = :item_id LIMIT 1"
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':path_id' => $pathId,
            ':item_id' => $itemId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function saveBase(int $userId, array $context, string $baseExplanation): array {
        $now = app_now();
        $contextJson = json_encode($context, JSON_UNESCAPED_UNICODE);
        $stmt = $this->pdo->prepare(
            "INSERT INTO learning_concepts (user_id, path_id, item_id, keyword, base_explanation, context_json, created_at, updated_at)
             VALUES (:user_id, :path_id, :item_id, :keyword, :base, :context_json, :created_at, :updated_at)
             ON CONFLICT(user_id, path_id, item_id) DO UPDATE SET
                keyword = :keyword2,
                base_explanation = :base2,
                context_json = :context_json2,
                updated_at = :updated_at2"
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':path_id' => (int)$context['path']['id'],
            ':item_id' => (int)$context['item']['id'],
            ':keyword' => $context['item']['keyword'],
            ':base' => $baseExplanation,
            ':context_json' => $contextJson,
            ':created_at' => $now,
            ':updated_at' => $now,
            ':keyword2' => $context['item']['keyword'],
            ':base2' => $baseExplanation,
            ':context_json2' => $contextJson,
            ':updated_at2' => $now,
        ]);

        return $this->findByItem((int)$context['path']['id'], (int)$context['item']['id'], $userId);
    }

    public function saveDeepExplanation(int $learningConceptId, string $deepExplanation): void {
        $stmt = $this->pdo->prepare(
            "UPDATE learning_concepts SET deep_explanation = :deep, updated_at = :updated_at WHERE id = :id"
        );
        $stmt->execute([
            ':deep' => $deepExplanation,
            ':updated_at' => app_now(),
            ':id' => $learningConceptId,
        ]);
    }

    public function addQnaLog(int $learningConceptId, int $userId, int $pathId, int $itemId, string $role, string $content, string $reasoningContent = ''): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO learning_qna_logs (learning_concept_id, user_id, path_id, item_id, role, content, reasoning_content)
             VALUES (:learning_concept_id, :user_id, :path_id, :item_id, :role, :content, :reasoning_content)"
        );
        $stmt->execute([
            ':learning_concept_id' => $learningConceptId,
            ':user_id' => $userId,
            ':path_id' => $pathId,
            ':item_id' => $itemId,
            ':role' => $role,
            ':content' => $content,
            ':reasoning_content' => $reasoningContent,
        ]);
    }

    public function getQnaHistory(int $learningConceptId, int $userId): array {
        $stmt = $this->pdo->prepare(
            "SELECT role, content, reasoning_content, created_at FROM learning_qna_logs
             WHERE learning_concept_id = :learning_concept_id AND user_id = :user_id
             ORDER BY id ASC"
        );
        $stmt->execute([
            ':learning_concept_id' => $learningConceptId,
            ':user_id' => $userId,
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function toResponse(array $concept, array $context): array {
        $pathId = (int)$concept['path_id'];
        $next = $context['next'] ?? null;
        $previous = $context['previous'] ?? null;

        $branches = [];
        if ($next) {
            $branches[] = [
                'direction_name' => '下一步：' . $next['keyword'],
                'next_keyword' => $next['keyword'],
                'reason' => $next['reason'] !== '' ? $next['reason'] : '继续学习路径中的下一个概念',
                'scope' => 'learning_path',
                'path_id' => $pathId,
                'item_id' => (int)$next['id'],
            ];
        }

        return [
            'scope' => 'learning_path',
            'keyword' => $concept['keyword'],
            'base_explanation' => $concept['base_explanation'],
            'deep_explanation' => $concept['deep_explanation'] ?? '',
            'branches' => $branches,
            'learning_concept_id' => (int)$concept['id'],
            'path_id' => $pathId,
            'item_id' => (int)$concept['item_id'],
            'order_index' => (int)$context['item']['order_index'],
            'path_title' => $context['path']['title'],
            'path_goal' => $context['path']['goal'],
            'item_reason' => $context['item']['reason'],
            'path_items' => $context['items'],
            'previous_step' => $previous ? [
                'item_id' => (int)$previous['id'],
                'order_index' => (int)$previous['order_index'],
                'keyword' => $previous['keyword'],
            ] : null,
            'next_step' => $next ? [
                'item_id' => (int)$next['id'],
                'order_index' => (int)$next['order_index'],
                'keyword' => $next['keyword'],
            ] : null,
        ];
    }

    private function ensureTables(): void {
        $this->pdo->exec("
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
                UNIQUE(user_id, path_id, item_id)
            )
        ");
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_qna_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                learning_concept_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                path_id INTEGER NOT NULL,
                item_id INTEGER NOT NULL,
                role TEXT NOT NULL,
                content TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_learning_concepts_user_path ON learning_concepts(user_id, path_id)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_learning_concepts_item ON learning_concepts(item_id)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_learning_qna_concept ON learning_qna_logs(learning_concept_id, id)");
    }
};
