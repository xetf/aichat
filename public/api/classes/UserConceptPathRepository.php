<?php
/**
 * @file UserConceptPathRepository.php
 * @brief 用户视角的链路化概念视图仓储。
 *
 * 一行 = (user_id, keyword, chain_signature) 唯一三元组：
 *   - base_explanation / branches_json / deep_explanation：该用户在该链路下对该概念的私有版本
 *   - chain_json：完整链路（含末端自身），用于前端跨会话恢复面包屑
 *   - last_visited_at：用于"按 keyword 取最近访问的链路" 还原面包屑
 */

require_once __DIR__ . '/ChainSignature.php';

class UserConceptPathRepository {
    /** @var PDO */
    private $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * 按主键查询单条记录。
     *
     * @param int    $userId
     * @param string $keyword
     * @param string $chainSignature
     * @return array|null
     */
    public function find(int $userId, string $keyword, string $chainSignature): ?array {
        $stmt = $this->pdo->prepare(
            "SELECT id, user_id, keyword, chain_signature, chain_json,
                    base_explanation, branches_json, deep_explanation,
                    first_visited_at, last_visited_at
               FROM user_concept_paths
              WHERE user_id = :uid AND keyword = :kw AND chain_signature = :sig
              LIMIT 1"
        );
        $stmt->execute([
            ':uid' => $userId,
            ':kw'  => $keyword,
            ':sig' => $chainSignature,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * 取该用户最近一次访问该 keyword 时所在的链路记录（用于恢复面包屑）。
     *
     * @param int    $userId
     * @param string $keyword
     * @return array|null
     */
    public function findLatestForKeyword(int $userId, string $keyword): ?array {
        $stmt = $this->pdo->prepare(
            "SELECT id, user_id, keyword, chain_signature, chain_json,
                    base_explanation, branches_json, deep_explanation,
                    first_visited_at, last_visited_at
               FROM user_concept_paths
              WHERE user_id = :uid AND keyword = :kw
              ORDER BY last_visited_at DESC, id DESC
              LIMIT 1"
        );
        $stmt->execute([
            ':uid' => $userId,
            ':kw'  => $keyword,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * 创建一条新记录（首次生成 base + branches 时调用）。
     * 失败时若是 UNIQUE 冲突会抛 PDOException，调用方决定是 retry-find 还是直接报错。
     *
     * @param int    $userId
     * @param string $keyword
     * @param array  $chain        完整链路（含末端自身）
     * @param string $chainSignature
     * @param string $baseExplanation
     * @param string $branchesJson
     * @return int 新行 id
     */
    public function create(
        int $userId,
        string $keyword,
        array $chain,
        string $chainSignature,
        string $baseExplanation,
        string $branchesJson
    ): int {
        $now = app_now();
        $stmt = $this->pdo->prepare(
            "INSERT INTO user_concept_paths
                (user_id, keyword, chain_signature, chain_json,
                 base_explanation, branches_json, deep_explanation,
                 first_visited_at, last_visited_at)
             VALUES
                (:uid, :kw, :sig, :cj, :base, :br, '', :now, :now2)"
        );
        $stmt->execute([
            ':uid'  => $userId,
            ':kw'   => $keyword,
            ':sig'  => $chainSignature,
            ':cj'   => json_encode($chain, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':base' => $baseExplanation,
            ':br'   => $branchesJson,
            ':now'  => $now,
            ':now2' => $now,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * 写入/更新某条记录的深度解析，并刷新 last_visited_at。
     *
     * @param int    $id 记录主键
     * @param string $deepExplanation
     */
    public function saveDeepExplanation(int $id, string $deepExplanation): void {
        $stmt = $this->pdo->prepare(
            "UPDATE user_concept_paths
                SET deep_explanation = :deep, last_visited_at = :now
              WHERE id = :id"
        );
        $stmt->execute([
            ':deep' => $deepExplanation,
            ':now'  => app_now(),
            ':id'   => $id,
        ]);
    }

    /**
     * 仅刷新 last_visited_at（命中缓存或纯访问时调用）。
     *
     * @param int $id
     */
    public function touchVisited(int $id): void {
        $stmt = $this->pdo->prepare(
            "UPDATE user_concept_paths SET last_visited_at = :now WHERE id = :id"
        );
        $stmt->execute([
            ':now' => app_now(),
            ':id'  => $id,
        ]);
    }

    /**
     * 反序列化 chain_json 为数组；失败返回空数组。
     *
     * @param array $row 仓储返回的行
     * @return array
     */
    public static function decodeChain(array $row): array {
        $cj = $row['chain_json'] ?? '';
        if ($cj === '') return [];
        $decoded = json_decode($cj, true);
        return is_array($decoded) ? $decoded : [];
    }
}
