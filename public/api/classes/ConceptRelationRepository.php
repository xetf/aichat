<?php
/**
 * @file ConceptRelationRepository.php
 * @brief 概念关系数据仓储 — 关系 CRUD、类型字典、对称规整、去重截断、图谱查询
 * @author Marx-Nexus Team
 *
 * 对应 SPEC：GRAPH_VIEW_SPEC.md §二、§四
 *
 * 核心职责：
 * 1. 关系类型字典（concept_relation_types）的 CRUD
 * 2. 关系（concept_relations）的 CRUD + 审核操作
 * 3. AI 批量写入时的字典序规整（对称关系）+ 去重 + 按置信度截断
 * 4. 图谱前端数据聚合
 */

require_once __DIR__ . '/Database.php';

class ConceptRelationRepository
{
    /** 合法的关系状态值 */
    public const STATUS_PENDING  = 'pending_review';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_REJECTED = 'rejected';
    public const VALID_STATUSES  = [self::STATUS_PENDING, self::STATUS_PUBLISHED, self::STATUS_REJECTED];

    /** 合法的来源值 */
    public const SOURCE_AI       = 'ai';
    public const SOURCE_MANUAL   = 'manual';
    public const SOURCE_IMPORTED = 'imported';
    public const VALID_SOURCES   = [self::SOURCE_AI, self::SOURCE_MANUAL, self::SOURCE_IMPORTED];

    /** 合法的线型 */
    public const VALID_LINE_STYLES = ['solid', 'dashed', 'dotted'];

    /**
     * 内置种子关系类型 key 列表（与 migration 014 的种子数据一一对应）
     * 这些类型不允许删除，但允许编辑 label/color/sort_order 等外观字段
     * AI prompt 里会用它们作为关系类型枚举的核心默认集
     */
    public const BUILTIN_TYPES = [
        'is_a', 'part_of', 'evolves_to', 'derives_from', 'causes',
        'opposite', 'critiques', 'prerequisite', 'applies_to', 'related',
    ];

    private PDO $pdo;

    /** @var array<string,array>|null 关系类型字典缓存（按 type_key 索引） */
    private ?array $typesCache = null;

    public function __construct()
    {
        $this->pdo = Database::getInstance()->getPDO();
    }

    // ================================================================
    // 关系类型字典（concept_relation_types）
    // ================================================================

    /**
     * 列出所有关系类型（按 sort_order 升序）
     *
     * @param bool $onlyEnabled 是否只列启用的
     */
    public function listTypes(bool $onlyEnabled = false): array
    {
        $sql = "SELECT type_key, label, description, is_directed, color, line_style, sort_order, enabled, updated_at
                FROM concept_relation_types";
        if ($onlyEnabled) {
            $sql .= " WHERE enabled = 1";
        }
        $sql .= " ORDER BY sort_order ASC, type_key ASC";
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 获取单个关系类型
     */
    public function getType(string $typeKey): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT type_key, label, description, is_directed, color, line_style, sort_order, enabled, updated_at
             FROM concept_relation_types WHERE type_key = :k"
        );
        $stmt->execute([':k' => $typeKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * 创建或更新关系类型（UPSERT）
     *
     * @param string $typeKey 类型 key（英文下划线），主键
     * @param array  $fields  label / description / is_directed / color / line_style / sort_order / enabled
     */
    public function saveType(string $typeKey, array $fields): void
    {
        $typeKey = trim($typeKey);
        if ($typeKey === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $typeKey)) {
            throw new InvalidArgumentException('type_key 只能包含小写字母、数字、下划线，且以字母开头');
        }
        $label = trim($fields['label'] ?? '');
        if ($label === '') {
            throw new InvalidArgumentException('label 不能为空');
        }
        $lineStyle = $fields['line_style'] ?? 'solid';
        if (!in_array($lineStyle, self::VALID_LINE_STYLES, true)) {
            throw new InvalidArgumentException('line_style 必须是 solid/dashed/dotted 之一');
        }
        $color = trim($fields['color'] ?? '#999999');
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            throw new InvalidArgumentException('color 必须是 #RRGGBB 格式');
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO concept_relation_types
                (type_key, label, description, is_directed, color, line_style, sort_order, enabled, updated_at)
            VALUES (:k, :l, :d, :dir, :c, :ls, :so, :en, :now)
            ON CONFLICT(type_key) DO UPDATE SET
                label = :l2,
                description = :d2,
                is_directed = :dir2,
                color = :c2,
                line_style = :ls2,
                sort_order = :so2,
                enabled = :en2,
                updated_at = :now2
        ");
        $now = app_now();
        $stmt->execute([
            ':k'    => $typeKey,
            ':l'    => $label,
            ':d'    => $fields['description'] ?? null,
            ':dir'  => !empty($fields['is_directed']) ? 1 : 0,
            ':c'    => $color,
            ':ls'   => $lineStyle,
            ':so'   => (int)($fields['sort_order'] ?? 0),
            ':en'   => !empty($fields['enabled']) ? 1 : 0,
            ':now'  => $now,
            ':l2'   => $label,
            ':d2'   => $fields['description'] ?? null,
            ':dir2' => !empty($fields['is_directed']) ? 1 : 0,
            ':c2'   => $color,
            ':ls2'  => $lineStyle,
            ':so2'  => (int)($fields['sort_order'] ?? 0),
            ':en2'  => !empty($fields['enabled']) ? 1 : 0,
            ':now2' => $now,
        ]);

        $this->typesCache = null; // 失效缓存
    }

    /**
     * 删除关系类型
     *
     * 两层守卫（顺序）：
     *   1. 内置种子类型永远不能删除（see BUILTIN_TYPES）
     *   2. 非内置类型在仍被关系引用时也不能删除
     *
     * @throws RuntimeException 当该类型是内置种子或仍被引用时
     */
    public function deleteType(string $typeKey): void
    {
        if (self::isBuiltinType($typeKey)) {
            throw new RuntimeException("内置关系类型「{$typeKey}」不允许删除（仅可编辑外观或禁用）");
        }

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM concept_relations WHERE relation_type = :k");
        $stmt->execute([':k' => $typeKey]);
        $refCount = (int)$stmt->fetchColumn();
        if ($refCount > 0) {
            throw new RuntimeException("无法删除：该类型仍被 {$refCount} 条关系引用，请先处理这些关系");
        }

        $this->pdo->prepare("DELETE FROM concept_relation_types WHERE type_key = :k")
                  ->execute([':k' => $typeKey]);
        $this->typesCache = null;
    }

    /**
     * 判断某关系类型 key 是否为内置种子类型
     */
    public static function isBuiltinType(string $typeKey): bool
    {
        return in_array($typeKey, self::BUILTIN_TYPES, true);
    }

    /**
     * 判断某类型是否为对称（无向）类型；不存在时返回 false
     */
    public function isSymmetric(string $typeKey): bool
    {
        $types = $this->getTypesIndexed();
        return isset($types[$typeKey]) && (int)$types[$typeKey]['is_directed'] === 0;
    }

    /**
     * 判断某类型是否启用
     */
    public function isTypeEnabled(string $typeKey): bool
    {
        $types = $this->getTypesIndexed();
        return isset($types[$typeKey]) && (int)$types[$typeKey]['enabled'] === 1;
    }

    /**
     * 获取启用类型的 key 列表（用于 AI prompt 动态枚举拼接）
     *
     * @return string[]
     */
    public function getEnabledTypeKeys(): array
    {
        $types = $this->getTypesIndexed();
        $keys = [];
        foreach ($types as $k => $row) {
            if ((int)$row['enabled'] === 1) {
                $keys[] = $k;
            }
        }
        return $keys;
    }

    // ================================================================
    // 关系 CRUD（concept_relations）
    // ================================================================

    /**
     * 写入或更新一条关系（UPSERT）
     * 自动按类型的 is_directed 规整 source/target
     *
     * @return int 关系 id
     */
    public function upsert(string $source, string $target, string $typeKey, array $fields = []): int
    {
        $source = trim($source);
        $target = trim($target);
        if ($source === '' || $target === '') {
            throw new InvalidArgumentException('source_keyword 和 target_keyword 均不能为空');
        }
        if ($source === $target) {
            throw new InvalidArgumentException('不允许自环关系（source === target）');
        }
        if (!$this->isTypeEnabled($typeKey)) {
            throw new InvalidArgumentException("关系类型 {$typeKey} 不存在或已禁用");
        }

        // 对称关系按字典序规整
        if ($this->isSymmetric($typeKey)) {
            [$source, $target] = $this->canonicalizeSymmetric($source, $target);
        }

        $description = $fields['description'] ?? null;
        $confidence  = isset($fields['confidence']) ? (float)$fields['confidence'] : 0.8;
        $confidence  = max(0.0, min(1.0, $confidence));
        $sourceType  = $fields['source'] ?? self::SOURCE_MANUAL;
        if (!in_array($sourceType, self::VALID_SOURCES, true)) {
            throw new InvalidArgumentException('无效的 source 来源值');
        }
        $status = $fields['status'] ?? self::STATUS_PENDING;
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new InvalidArgumentException('无效的 status 值');
        }
        $createdBy = isset($fields['created_by']) ? (int)$fields['created_by'] : null;

        $stmt = $this->pdo->prepare("
            INSERT INTO concept_relations
                (source_keyword, target_keyword, relation_type, description, confidence,
                 source, status, created_by, created_at, updated_at)
            VALUES (:s, :t, :tp, :d, :c, :src, :st, :uid, :now, :now2)
            ON CONFLICT(source_keyword, target_keyword, relation_type) DO UPDATE SET
                description = :d2,
                confidence = :c2,
                source = :src2,
                status = :st2,
                updated_at = :now3
        ");
        $now = app_now();
        $stmt->execute([
            ':s' => $source, ':t' => $target, ':tp' => $typeKey,
            ':d' => $description, ':c' => $confidence,
            ':src' => $sourceType, ':st' => $status, ':uid' => $createdBy,
            ':now' => $now, ':now2' => $now,
            ':d2' => $description, ':c2' => $confidence,
            ':src2' => $sourceType, ':st2' => $status, ':now3' => $now,
        ]);

        // 取 id（UPSERT 后 lastInsertId 在更新分支可能为 0，改用查询）
        $sel = $this->pdo->prepare(
            "SELECT id FROM concept_relations WHERE source_keyword=:s AND target_keyword=:t AND relation_type=:tp"
        );
        $sel->execute([':s' => $source, ':t' => $target, ':tp' => $typeKey]);
        return (int)$sel->fetchColumn();
    }

    /**
     * 批量写入来自某个 source 的关系（AI 生成场景）
     * 步骤：内存去重 → 按 confidence 降序 → 截断 → 逐条 upsert
     *
     * @param string $sourceKeyword  源概念
     * @param array  $relations      [['target'=>..., 'type'=>..., 'description'=>..., 'confidence'=>...], ...]
     * @param int    $maxKeep        最多保留条数
     * @param string $defaultStatus  默认状态（published / pending_review）
     * @param int|null $createdBy    触发用户 id
     *
     * @return array ['saved'=>int, 'rejected'=>[['index'=>i, 'reason'=>'...'], ...]]
     */
    public function batchUpsertForSource(
        string $sourceKeyword,
        array $relations,
        int $maxKeep,
        string $defaultStatus = self::STATUS_PENDING,
        ?int $createdBy = null
    ): array {
        $rejected = [];
        $canonical = []; // key: "target|type"，value: 最高 confidence 的那条
        $validKeywords = $this->loadValidKeywords();

        // 1. 校验 + 内存去重（同 target+type 保留 confidence 最高）
        foreach ($relations as $idx => $r) {
            $target = trim($r['target'] ?? '');
            $type   = trim($r['type'] ?? '');
            $conf   = isset($r['confidence']) ? (float)$r['confidence'] : 0.0;

            if ($target === '' || $type === '') {
                $rejected[] = ['index' => $idx, 'reason' => 'target 或 type 为空'];
                continue;
            }
            if ($target === $sourceKeyword) {
                $rejected[] = ['index' => $idx, 'reason' => '自环关系（target === source）'];
                continue;
            }
            if (!isset($validKeywords[$target])) {
                $rejected[] = ['index' => $idx, 'reason' => "target 概念不存在: {$target}"];
                continue;
            }
            if (!$this->isTypeEnabled($type)) {
                $rejected[] = ['index' => $idx, 'reason' => "关系类型不存在或已禁用: {$type}"];
                continue;
            }

            $dedupKey = $target . '|' . $type;
            if (!isset($canonical[$dedupKey]) || $canonical[$dedupKey]['confidence'] < $conf) {
                $canonical[$dedupKey] = [
                    'target' => $target,
                    'type' => $type,
                    'description' => $r['description'] ?? null,
                    'confidence' => $conf,
                    // 可选：逐条指定 status（例如 confidence 达阈自动审批）。
                    // 为 null 则回退到 $defaultStatus。
                    'status' => isset($r['status']) && in_array($r['status'], self::VALID_STATUSES, true)
                        ? $r['status'] : null,
                    'original_index' => $idx,
                ];
            }
        }

        // 2. 按 confidence 降序排序
        $sorted = array_values($canonical);
        usort($sorted, function ($a, $b) {
            return $b['confidence'] <=> $a['confidence'];
        });

        // 3. 截断到 $maxKeep
        $kept = array_slice($sorted, 0, $maxKeep);
        $dropped = array_slice($sorted, $maxKeep);
        foreach ($dropped as $d) {
            $rejected[] = [
                'index' => $d['original_index'],
                'reason' => "超出上限 {$maxKeep}（confidence={$d['confidence']}）",
            ];
        }

        // 4. 逐条 upsert（事务保护）
        $saved = 0;
        $this->pdo->beginTransaction();
        try {
            foreach ($kept as $k) {
                $this->upsert($sourceKeyword, $k['target'], $k['type'], [
                    'description' => $k['description'],
                    'confidence'  => $k['confidence'],
                    'source'      => self::SOURCE_AI,
                    'status'      => $k['status'] ?? $defaultStatus,
                    'created_by'  => $createdBy,
                ]);
                $saved++;
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return ['saved' => $saved, 'rejected' => $rejected];
    }

    /**
     * 获取单条关系
     */
    public function getById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT cr.*, crt.label AS type_label, crt.color, crt.line_style, crt.is_directed
             FROM concept_relations cr
             LEFT JOIN concept_relation_types crt ON cr.relation_type = crt.type_key
             WHERE cr.id = :id"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * 分页列表（后台审核用）
     * 支持筛选：status / relation_type / source / source_keyword / target_keyword / search（description 模糊）
     */
    public function listRelations(array $filters = [], int $page = 1, int $limit = 50): array
    {
        $where = ['1=1'];
        $params = [];
        if (!empty($filters['status'])) {
            $where[] = 'cr.status = :status';
            $params[':status'] = $filters['status'];
        }
        if (!empty($filters['relation_type'])) {
            $where[] = 'cr.relation_type = :rt';
            $params[':rt'] = $filters['relation_type'];
        }
        if (!empty($filters['source'])) {
            $where[] = 'cr.source = :src';
            $params[':src'] = $filters['source'];
        }
        if (!empty($filters['source_keyword'])) {
            $where[] = 'cr.source_keyword = :sk';
            $params[':sk'] = $filters['source_keyword'];
        }
        if (!empty($filters['target_keyword'])) {
            $where[] = 'cr.target_keyword = :tk';
            $params[':tk'] = $filters['target_keyword'];
        }
        if (!empty($filters['keyword'])) {
            // 同时搜索 source 或 target
            $where[] = '(cr.source_keyword = :kw OR cr.target_keyword = :kw2)';
            $params[':kw'] = $filters['keyword'];
            $params[':kw2'] = $filters['keyword'];
        }
        if (!empty($filters['search'])) {
            $where[] = 'cr.description LIKE :s';
            $params[':s'] = '%' . $filters['search'] . '%';
        }
        $whereSql = implode(' AND ', $where);
        $offset = max(0, ($page - 1) * $limit);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM concept_relations cr WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $this->pdo->prepare("
            SELECT cr.id, cr.source_keyword, cr.target_keyword, cr.relation_type, cr.description,
                   cr.confidence, cr.source, cr.status, cr.created_at, cr.updated_at,
                   cr.created_by, cr.reviewed_by, cr.reviewed_at,
                   crt.label AS type_label, crt.color, crt.line_style, crt.is_directed
            FROM concept_relations cr
            LEFT JOIN concept_relation_types crt ON cr.relation_type = crt.type_key
            WHERE {$whereSql}
            ORDER BY cr.id DESC
            LIMIT :l OFFSET :o
        ");
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':l', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':o', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'relations' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * 更新单条关系的部分字段（人工编辑用）
     * 允许修改：relation_type / description / confidence / status
     */
    public function updateFields(int $id, array $fields, ?int $reviewerId = null): void
    {
        $existing = $this->getById($id);
        if ($existing === null) {
            throw new RuntimeException("关系 #{$id} 不存在");
        }

        $sets = [];
        $params = [':id' => $id];

        if (array_key_exists('relation_type', $fields)) {
            if (!$this->isTypeEnabled($fields['relation_type'])) {
                throw new InvalidArgumentException("关系类型不存在或已禁用: {$fields['relation_type']}");
            }
            $sets[] = 'relation_type = :rt';
            $params[':rt'] = $fields['relation_type'];

            // 若类型从有向改为无向，可能需要规整 source/target
            if ($this->isSymmetric($fields['relation_type'])) {
                [$s2, $t2] = $this->canonicalizeSymmetric($existing['source_keyword'], $existing['target_keyword']);
                $sets[] = 'source_keyword = :s2';
                $sets[] = 'target_keyword = :t2';
                $params[':s2'] = $s2;
                $params[':t2'] = $t2;
            }
        }
        if (array_key_exists('description', $fields)) {
            $sets[] = 'description = :d';
            $params[':d'] = $fields['description'];
        }
        if (array_key_exists('confidence', $fields)) {
            $c = max(0.0, min(1.0, (float)$fields['confidence']));
            $sets[] = 'confidence = :c';
            $params[':c'] = $c;
        }
        if (array_key_exists('status', $fields)) {
            if (!in_array($fields['status'], self::VALID_STATUSES, true)) {
                throw new InvalidArgumentException('无效的 status 值');
            }
            $sets[] = 'status = :st';
            $params[':st'] = $fields['status'];
            if ($reviewerId !== null) {
                $sets[] = 'reviewed_by = :rb';
                $sets[] = 'reviewed_at = :ra';
                $params[':rb'] = $reviewerId;
                $params[':ra'] = app_now();
            }
        }

        if (empty($sets)) {
            return; // 无更新
        }
        $sets[] = 'updated_at = :now';
        $params[':now'] = app_now();

        $sql = "UPDATE concept_relations SET " . implode(', ', $sets) . " WHERE id = :id";
        $this->pdo->prepare($sql)->execute($params);
    }

    /**
     * 批量更新状态（审核通过/驳回）
     */
    public function batchUpdateStatus(array $ids, string $status, ?int $reviewerId = null): int
    {
        if (empty($ids)) return 0;
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new InvalidArgumentException('无效的 status 值');
        }
        $ids = array_values(array_map('intval', $ids));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $sql = "UPDATE concept_relations SET status = ?, updated_at = ?";
        $params = [$status, app_now()];
        if ($reviewerId !== null) {
            $sql .= ", reviewed_by = ?, reviewed_at = ?";
            $params[] = $reviewerId;
            $params[] = app_now();
        }
        $sql .= " WHERE id IN ({$ph})";
        $params = array_merge($params, $ids);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * 批量物理删除
     */
    public function batchDelete(array $ids): int
    {
        if (empty($ids)) return 0;
        $ids = array_values(array_map('intval', $ids));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("DELETE FROM concept_relations WHERE id IN ({$ph})");
        $stmt->execute($ids);
        return $stmt->rowCount();
    }

    // ================================================================
    // 图谱查询
    // ================================================================

    /**
     * 获取图谱数据：已发布关系 + 过滤
     *
     * @param float    $minConfidence 置信度下限
     * @param string[] $includeTypes  关系类型白名单，空=全部
     * @param string[] $limitKeywords 限制只返回这些 keyword 相关的关系；空=全部
     * @param string   $keywordMode   'either'（默认，OR：任一端在 limitKeywords）/ 'both'（AND：两端都在）
     *
     * @return array ['relations' => [...]] （节点由调用方通过 ConceptRepository / concept_nodes 单独取）
     */
    public function getGraphRelations(
        float $minConfidence = 0.0,
        array $includeTypes = [],
        array $limitKeywords = [],
        string $keywordMode = 'either'
    ): array {
        $where = ["cr.status = '" . self::STATUS_PUBLISHED . "'"];
        $params = [];
        if ($minConfidence > 0.0) {
            $where[] = 'cr.confidence >= :mc';
            $params[':mc'] = $minConfidence;
        }
        if (!empty($includeTypes)) {
            $placeholders = [];
            foreach ($includeTypes as $i => $t) {
                $key = ':t' . $i;
                $placeholders[] = $key;
                $params[$key] = $t;
            }
            $where[] = 'cr.relation_type IN (' . implode(',', $placeholders) . ')';
        }
        if (!empty($limitKeywords)) {
            $srcPlaceholders = [];
            $tgtPlaceholders = [];
            foreach ($limitKeywords as $i => $kw) {
                $ks = ':ks' . $i;
                $kt = ':kt' . $i;
                $srcPlaceholders[] = $ks;
                $tgtPlaceholders[] = $kt;
                $params[$ks] = $kw;
                $params[$kt] = $kw;
            }
            $combinator = ($keywordMode === 'both') ? ' AND ' : ' OR ';
            $where[] = '(cr.source_keyword IN (' . implode(',', $srcPlaceholders) .
                      ')' . $combinator . 'cr.target_keyword IN (' . implode(',', $tgtPlaceholders) . '))';
        }
        $sql = "SELECT cr.source_keyword, cr.target_keyword, cr.relation_type,
                       cr.description, cr.confidence
                FROM concept_relations cr
                WHERE " . implode(' AND ', $where);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ================================================================
    // 统计
    // ================================================================

    /**
     * 按状态统计数量
     */
    public function countByStatus(): array
    {
        $rows = $this->pdo->query("SELECT status, COUNT(*) AS cnt FROM concept_relations GROUP BY status")
                          ->fetchAll(PDO::FETCH_ASSOC);
        $result = [self::STATUS_PENDING => 0, self::STATUS_PUBLISHED => 0, self::STATUS_REJECTED => 0];
        foreach ($rows as $r) {
            if (isset($result[$r['status']])) {
                $result[$r['status']] = (int)$r['cnt'];
            }
        }
        $result['total'] = array_sum($result);
        return $result;
    }

    /**
     * 判断某概念是否已经被 AI 分析过（存在任意由 AI 生成的关系）
     */
    public function hasAIAnalyzed(string $keyword): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM concept_relations
             WHERE source_keyword = :k AND source = 'ai' LIMIT 1"
        );
        $stmt->execute([':k' => $keyword]);
        return (bool)$stmt->fetchColumn();
    }

    // ================================================================
    // 私有工具方法
    // ================================================================

    /**
     * 对称关系字典序规整：返回 (source, target) 保证 source <= target
     *
     * @return array{0:string,1:string}
     */
    private function canonicalizeSymmetric(string $source, string $target): array
    {
        return strcmp($source, $target) <= 0 ? [$source, $target] : [$target, $source];
    }

    /**
     * 加载关系类型缓存（按 type_key 索引）
     */
    private function getTypesIndexed(): array
    {
        if ($this->typesCache !== null) {
            return $this->typesCache;
        }
        $rows = $this->pdo->query(
            "SELECT type_key, label, is_directed, enabled FROM concept_relation_types"
        )->fetchAll(PDO::FETCH_ASSOC);
        $indexed = [];
        foreach ($rows as $r) {
            $indexed[$r['type_key']] = $r;
        }
        $this->typesCache = $indexed;
        return $indexed;
    }

    /**
     * 加载所有已发布概念的 keyword 集合（用于 AI target 校验）
     *
     * @return array<string,true>
     */
    private function loadValidKeywords(): array
    {
        $rows = $this->pdo->query("SELECT keyword FROM concept_nodes")->fetchAll(PDO::FETCH_COLUMN);
        $set = [];
        foreach ($rows as $k) {
            $set[$k] = true;
        }
        return $set;
    }
}
