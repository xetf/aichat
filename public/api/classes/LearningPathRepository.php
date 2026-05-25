<?php
/**
 * @file LearningPathRepository.php
 * @brief 学习路径数据仓储层。负责 learning_paths + learning_path_items 表的 CRUD 操作。
 *        支持路径保存、列表查询、删除、概念存在性校验。
 * @author Marx-Nexus Team
 * @version 1.0.0
 */

require_once __DIR__ . '/../bootstrap.php';

class LearningPathRepository {
    /** @var PDO 数据库连接 */
    private $pdo;

    /**
     * 构造函数
     *
     * @param PDO $pdo 已建立好的 PDO 连接
     */
    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensurePathVersionColumns();
        $this->ensureLearningConceptTables();
    }

    // ============================================================
    // 路径主表操作
    // ============================================================

    /**
     * 保存学习路径（含所有步骤项）
     *
     * @param int    $userId      用户 ID
     * @param string $title       路径标题
     * @param string $goal        学习目标描述
     * @param string $estimatedTime 预计用时（可选）
     * @param array  $items       步骤项数组 [['keyword'=>'...','reason'=>'...'], ...]
     * @return array 新建后的完整路径数据（含 id + items）
     */
    public function save($userId, $title, $goal, $estimatedTime, array $items, $pathType = 'standard', $parentPathId = null) {
        $pathType = $pathType === 'ultra_detail' ? 'ultra_detail' : 'standard';
        $parentPathId = $parentPathId ? (int)$parentPathId : null;

        // 1. 插入主表记录
        $stmt = $this->pdo->prepare(
            "INSERT INTO learning_paths (title, goal, estimated_time, owner_type, owner_id, path_type, parent_path_id)
             VALUES (:title, :goal, :est_time, 'user', :owner_id, :path_type, :parent_path_id)"
        );
        $stmt->execute([
            'title'          => $title,
            'goal'           => $goal,
            'est_time'       => (string)$estimatedTime,
            'owner_id'       => $userId,
            'path_type'      => $pathType,
            'parent_path_id' => $parentPathId,
        ]);
        $pathId = (int)$this->pdo->lastInsertId();

        // 2. 批量插入步骤项
        $itemStmt = $this->pdo->prepare(
            "INSERT INTO learning_path_items (path_id, order_index, keyword, reason)
             VALUES (:path_id, :order_idx, :keyword, :reason)"
        );

        foreach ($items as $index => $item) {
            $itemStmt->execute([
                'path_id'   => $pathId,
                'order_idx' => $index + 1,
                'keyword'   => trim($item['keyword']),
                'reason'    => trim($item['reason']),
            ]);
        }

        return $this->findById($pathId, $userId);
    }

    public function findUltraDetailByParent($parentPathId, $userId) {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM learning_paths
             WHERE parent_path_id = :parent_path_id
               AND owner_id = :owner_id
               AND owner_type = 'user'
               AND path_type = 'ultra_detail'
             ORDER BY created_at DESC
             LIMIT 1"
        );
        $stmt->execute([
            'parent_path_id' => (int)$parentPathId,
            'owner_id' => $userId,
        ]);
        $pathId = $stmt->fetchColumn();

        return $pathId ? $this->findById((int)$pathId, $userId) : null;
    }

    /**
     * 按 ID 获取单条完整路径（含步骤项 + 已学标记）
     *
     * @param int $pathId  路径 ID
     * @param int $userId  用户 ID（权限校验）
     * @return array|null 完整路径数据，含 items[] 和 learned_keywords[]
     */
    public function findById($pathId, $userId) {
        // 查主表
        $stmt = $this->pdo->prepare(
            "SELECT id, title, goal, estimated_time, owner_id, path_type, parent_path_id, created_at
             FROM learning_paths WHERE id = :id AND owner_id = :owner_id AND owner_type = 'user'"
        );
        $stmt->execute(['id' => $pathId, 'owner_id' => $userId]);
        $path = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$path) {
            return null;
        }

        // 查步骤项（按顺序排列）
        $itemStmt = $this->pdo->prepare(
            "SELECT id, order_index, keyword, reason FROM learning_path_items
             WHERE path_id = :path_id ORDER BY order_index ASC"
        );
        $itemStmt->execute(['path_id' => $pathId]);
        $path['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        // 查已学关键词（关联学习概念专库）
        $path['learned_keywords'] = $this->getLearnedKeywords($userId);
        $path['learned_item_ids'] = $this->getLearnedItemIds($userId, $pathId);
        $path['ultra_detail_path'] = $this->findUltraDetailSummary((int)$pathId, $userId);

        return $path;
    }

    /**
     * 获取用户的所有学习路径列表（简要信息，不含步骤详情）
     *
     * @param int    $userId 用户 ID
     * @param int    $limit  返回条数上限
     * @param int    $offset 偏移量
     * @return array 路径数组
     */
    public function listByOwner($userId, $limit = 20, $offset = 0) {
        $stmt = $this->pdo->prepare(
            "SELECT lp.id, lp.title, lp.goal, lp.estimated_time, lp.path_type, lp.parent_path_id, lp.created_at,
                    (SELECT COUNT(*) FROM learning_path_items lpi WHERE lpi.path_id = lp.id) AS item_count,
                    (SELECT COUNT(*) FROM learning_concepts lc
                     WHERE lc.path_id = lp.id AND lc.user_id = lp.owner_id) AS learned_count
             FROM learning_paths lp
             WHERE lp.owner_id = :owner_id AND lp.owner_type = 'user'
             ORDER BY lp.created_at DESC
             LIMIT :limit OFFSET :offset"
        );
        $stmt->execute([
            'owner_id' => $userId,
            'limit'    => $limit,
            'offset'   => $offset,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function userOwnsPath($pathId, $userId): bool {
        if (!$pathId) {
            return false;
        }

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM learning_paths
             WHERE id = :id AND owner_id = :owner_id AND owner_type = 'user'"
        );
        $stmt->execute(['id' => (int)$pathId, 'owner_id' => $userId]);

        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * 删除一条学习路径（级联删除其所有步骤项）
     *
     * @param int $pathId 路径 ID
     * @param int $userId 用户 ID（权限校验）
     * @return bool 是否实际删除了记录
     */
    public function remove($pathId, $userId) {
        $stmt = $this->pdo->prepare(
            "DELETE FROM learning_paths WHERE id = :id AND owner_id = :owner_id AND owner_type = 'user'"
        );
        $stmt->execute(['id' => $pathId, 'owner_id' => $userId]);

        return $stmt->rowCount() > 0;
    }

    // ============================================================
    // 辅助方法：概念校验与已学查询
    // ============================================================

    /**
     * 批量校验关键词是否存在于 concept_nodes 表
     * 返回每个关键词的存在状态，供前端标记"待探索"或"已入库"
     *
     * @param array $keywords 关键词数组
     * @return array { keyword: bool } 的映射，true=已存在于库中
     */
    public function checkKeywordsExist(array $keywords) {
        if (empty($keywords)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($keywords), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT keyword FROM concept_nodes WHERE keyword IN ($placeholders)"
        );
        $stmt->execute($keywords);

        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

        $result = [];
        foreach ($keywords as $kw) {
            $result[$kw] = in_array(trim($kw), $existing, true);
        }
        return $result;
    }

    /**
     * 获取用户已学过的学习路径概念关键词集合
     * 用于在路线图中标记 ✅ 已掌握
     *
     * @param int $userId 用户 ID
     * @return array 已学关键词字符串数组
     */
    private function getLearnedKeywords($userId) {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT keyword FROM learning_concepts
             WHERE user_id = :user_id"
        );
        $stmt->execute(['user_id' => $userId]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN, 0);
    }

    private function getLearnedItemIds($userId, $pathId) {
        $stmt = $this->pdo->prepare(
            "SELECT item_id FROM learning_concepts
             WHERE user_id = :user_id AND path_id = :path_id"
        );
        $stmt->execute(['user_id' => $userId, 'path_id' => $pathId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));
    }

    private function findUltraDetailSummary($parentPathId, $userId) {
        $stmt = $this->pdo->prepare(
            "SELECT lp.id, lp.title, lp.goal, lp.estimated_time, lp.path_type, lp.parent_path_id, lp.created_at,
                    (SELECT COUNT(*) FROM learning_path_items lpi WHERE lpi.path_id = lp.id) AS item_count
             FROM learning_paths lp
             WHERE lp.parent_path_id = :parent_path_id
               AND lp.owner_id = :owner_id
               AND lp.owner_type = 'user'
               AND lp.path_type = 'ultra_detail'
             ORDER BY lp.created_at DESC
             LIMIT 1"
        );
        $stmt->execute([
            'parent_path_id' => $parentPathId,
            'owner_id' => $userId,
        ]);
        $summary = $stmt->fetch(PDO::FETCH_ASSOC);

        return $summary ?: null;
    }

    private function ensurePathVersionColumns() {
        $columns = $this->pdo->query("PRAGMA table_info(learning_paths)")->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($columns, 'name');

        if (!in_array('path_type', $names, true)) {
            $this->pdo->exec("ALTER TABLE learning_paths ADD COLUMN path_type TEXT NOT NULL DEFAULT 'standard'");
        }

        if (!in_array('parent_path_id', $names, true)) {
            $this->pdo->exec("ALTER TABLE learning_paths ADD COLUMN parent_path_id INTEGER DEFAULT NULL");
        }

        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_lp_type_parent ON learning_paths(path_type, parent_path_id)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_lp_parent ON learning_paths(parent_path_id)");
    }

    private function ensureLearningConceptTables() {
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
}
