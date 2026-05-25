<?php
/**
 * @file ConceptRepository.php
 * @brief 概念数据仓储 — 列表(含metadata)、单条获取、保存、状态统计
 */

require_once __DIR__ . '/Database.php';

class ConceptRepository
{
    private PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::getInstance()->getPDO();
    }

    /** 分页列表 — LEFT JOIN metadata，支持 status/source/search 筛选 */
    public function listConcepts(array $filters = [], int $page = 1, int $limit = 20): array
    {
        $where = ['1=1'];
        $params = [];
        if (!empty($filters['status'])) {
            $where[] = 'COALESCE(cm.status, \'published\') = :status';
            $params[':status'] = $filters['status'];
        }
        if (!empty($filters['source'])) {
            $where[] = 'cm.source = :source';
            $params[':source'] = $filters['source'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(cn.keyword LIKE :s OR cn.base_explanation LIKE :s2)';
            $params[':s'] = '%' . $filters['search'] . '%';
            $params[':s2'] = '%' . $filters['search'] . '%';
        }
        $whereSql = implode(' AND ', $where);
        $offset = ($page - 1) * $limit;

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM concept_nodes cn LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare("
            SELECT cn.id, cn.keyword, cn.base_explanation, cn.deep_explanation,
                   cn.branches_json, cn.created_at,
                   COALESCE(cm.status, 'published') AS status,
                   COALESCE(cm.source, 'manual') AS source,
                   cm.aliases_json, cm.tags_json, cm.difficulty, cm.updated_at,
                   cd.discoverer_id, cd.discovered_at, cd.trigger_keyword,
                   u.display_name AS discoverer_name
            FROM concept_nodes cn
            LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
            LEFT JOIN concept_discoveries cd ON cn.keyword = cd.keyword
            LEFT JOIN users u ON cd.discoverer_id = u.id
            WHERE {$whereSql}
            ORDER BY cn.id DESC LIMIT :l OFFSET :o
        ");
        $params[':l'] = $limit;
        $params[':o'] = $offset;
        $stmt->execute($params);

        return [
            'concepts' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /** 获取单个概念完整数据（JOIN metadata） */
    public function getByKeyword(string $keyword): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT cn.*, COALESCE(cm.status, 'published') AS status,
                   COALESCE(cm.source, 'manual') AS source,
                   cm.aliases_json, cm.tags_json, cm.difficulty,
                   cm.published_at, cm.updated_at
            FROM concept_nodes cn
            LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
            WHERE cn.keyword = :k
        ");
        $stmt->execute([':k' => $keyword]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** 创建或更新概念（核心字段 + metadata） */
    public function save(string $keyword, array $fields): void
    {
        $base = $fields['base_explanation'] ?? '';
        $deep = $fields['deep_explanation'] ?? null;
        $branches = $fields['branches_json'] ?? '[]';
        $status = $fields['status'] ?? 'draft';
        $source = $fields['source'] ?? 'manual';
        $aliases = $fields['aliases_json'] ?? null;
        $tags = $fields['tags_json'] ?? null;
        $difficulty = $fields['difficulty'] ?? null;

        $check = $this->pdo->prepare("SELECT keyword FROM concept_nodes WHERE keyword = :k");
        $check->execute([':k' => $keyword]);
        $exists = (bool) $check->fetch();

        $this->pdo->beginTransaction();
        try {
            if ($exists) {
                $this->pdo->prepare("
                    UPDATE concept_nodes SET base_explanation=:b, deep_explanation=:d, branches_json=:br
                    WHERE keyword=:k
                ")->execute([':b'=>$base, ':d'=>$deep, ':br'=>$branches, ':k'=>$keyword]);
            } else {
                $this->pdo->prepare("
                    INSERT INTO concept_nodes (keyword, base_explanation, deep_explanation, branches_json)
                    VALUES (:k, :b, :d, :br)
                ")->execute([':k'=>$keyword, ':b'=>$base, ':d'=>$deep, ':br'=>$branches]);
            }

            // 处理 published_at
            $pubAt = null;
            if ($status === 'published') {
                $existing = $this->pdo->prepare("SELECT status, published_at FROM concept_metadata WHERE keyword=:k");
                $existing->execute([':k'=>$keyword]);
                $old = $existing->fetch(PDO::FETCH_ASSOC);
                if ($old && $old['status'] !== 'published') {
                    $pubAt = date('Y-m-d H:i:s');
                } elseif ($old && $old['published_at']) {
                    $pubAt = $old['published_at'];
                } else {
                    $pubAt = date('Y-m-d H:i:s');
                }
            }

            $now = app_now();
            $this->pdo->prepare("
                INSERT INTO concept_metadata (keyword, status, source, aliases_json, tags_json, difficulty, published_at, updated_at)
                VALUES (:k, :st, :so, :al, :tg, :df, :pa, :now)
                ON CONFLICT(keyword) DO UPDATE SET
                    status=:st2, source=:so2, aliases_json=:al2, tags_json=:tg2,
                    difficulty=:df2, published_at=COALESCE(:pa2, published_at),
                    updated_at=:now2
            ")->execute([
                ':k'=>$keyword, ':st'=>$status, ':so'=>$source, ':al'=>$aliases, ':tg'=>$tags,
                ':df'=>$difficulty, ':pa'=>$pubAt, ':now'=>$now,
                ':st2'=>$status, ':so2'=>$source, ':al2'=>$aliases, ':tg2'=>$tags,
                ':df2'=>$difficulty, ':pa2'=>$pubAt, ':now2'=>$now,
            ]);

            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** 按状态统计数量 */
    public function countByStatus(): array
    {
        $rows = $this->pdo->query("
            SELECT COALESCE(cm.status, 'published') AS status, COUNT(*) AS cnt
            FROM concept_nodes cn
            LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
            GROUP BY COALESCE(cm.status, 'published')
        ")->fetchAll(PDO::FETCH_ASSOC);

        $result = ['draft'=>0, 'pending_review'=>0, 'published'=>0, 'archived'=>0, 'rejected'=>0];
        foreach ($rows as $r) {
            if (isset($result[$r['status']])) {
                $result[$r['status']] = (int) $r['cnt'];
            }
        }
        $result['total'] = array_sum($result);
        return $result;
    }
}
