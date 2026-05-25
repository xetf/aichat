<?php
/**
 * @file FavoriteRepository.php
 * @brief 收藏仓储类。负责 favorites 表的查询和增删操作。
 *        支持已登录用户(user)和匿名用户(anonymous)两种模式。
 * @author Marx-Nexus Team
 * @version 2.0.0
 */

class FavoriteRepository {
    /** @var PDO 收藏仓储使用的 PDO 连接 */
    private $pdo;

    /**
     * @param PDO $pdo 已建立好的 PDO 连接
     */
    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    // ===== 旧版兼容接口（仅用 owner_id，匿名模式） =====

    /**
     * 列出指定 owner_id 下的全部收藏（旧版兼容）。
     *
     * @param string $ownerId 收藏归属标识
     * @return array 收藏项数组
     */
    public function listByOwnerId($ownerId) {
        return $this->listByOwner($ownerId, 'anonymous');
    }

    /**
     * 查询某条收藏记录（旧版兼容）。
     *
     * @param string $ownerId 收藏归属标识
     * @param string $keyword 概念关键字
     * @return array|null 收藏项数据
     */
    public function findByOwnerAndKeyword($ownerId, $keyword) {
        return $this->findByOwner($ownerId, 'anonymous', $keyword);
    }

    /**
     * 判断某概念是否已被收藏（旧版兼容）。
     *
     * @param string $ownerId 收藏归属标识
     * @param string $keyword 概念关键字
     * @return bool 是否已收藏
     */
    public function exists($ownerId, $keyword) {
        return $this->findByOwnerAndKeyword($ownerId, $keyword) !== null;
    }

    /**
     * 新增收藏（旧版兼容，匿名模式）。
     *
     * @param string $ownerId 收藏归属标识
     * @param string $keyword 概念关键字
     * @return array 新增后的收藏项数据
     */
    public function add($ownerId, $keyword) {
        return $this->addTyped($ownerId, 'anonymous', $keyword);
    }

    /**
     * 取消收藏（旧版兼容，匿名模式）。
     *
     * @param string $ownerId 收藏归属标识
     * @param string $keyword 概念关键字
     * @return bool 是否实际删除了记录
     */
    public function remove($ownerId, $keyword) {
        return $this->removeTyped($ownerId, 'anonymous', $keyword);
    }

    // ===== 新版接口（支持 owner_type） =====

    /**
     * 列出指定所有者下的全部收藏。
     *
     * @param string $ownerId 所有者 ID（user_id 或 client_id）
     * @param string $ownerType 所有者类型：'user' 或 'anonymous'
     * @return array 收藏项数组
     */
    public function listByOwner($ownerId, $ownerType = 'anonymous') {
        $stmt = $this->pdo->prepare(
            "SELECT
                f.id,
                f.keyword,
                f.owner_type,
                f.source_type,
                f.path_id,
                f.item_id,
                COALESCE(c.base_explanation, '') AS base_explanation,
                f.created_at
             FROM favorites f
             LEFT JOIN concept_nodes c ON c.keyword = f.keyword
             WHERE f.owner_id = :owner_id AND f.owner_type = :owner_type
             ORDER BY f.created_at DESC"
        );
        $stmt->execute([
            'owner_id' => $ownerId,
            'owner_type' => $ownerType
        ]);

        return $stmt->fetchAll();
    }

    /**
     * 查询某条收藏记录（带类型）。
     *
     * @param string $ownerId 所有者 ID
     * @param string $ownerType 所有者类型
     * @param string $keyword 概念关键字
     * @return array|null 收藏项数据
     */
    public function findByOwner($ownerId, $ownerType, $keyword, $sourceType = 'home') {
        $stmt = $this->pdo->prepare(
            "SELECT
                f.id,
                f.keyword,
                f.owner_type,
                f.source_type,
                f.path_id,
                f.item_id,
                COALESCE(c.base_explanation, '') AS base_explanation,
                f.created_at
             FROM favorites f
             LEFT JOIN concept_nodes c ON c.keyword = f.keyword
             WHERE f.owner_id = :owner_id
               AND f.owner_type = :owner_type
               AND f.keyword = :keyword
               AND f.source_type = :source_type
             LIMIT 1"
        );
        $stmt->execute([
            'owner_id'    => $ownerId,
            'owner_type'  => $ownerType,
            'keyword'     => $keyword,
            'source_type' => $sourceType
        ]);

        $result = $stmt->fetch();
        return $result ?: null;
    }

    /**
     * 新增收藏（带所有者类型）。若已存在则幂等返回已有记录。
     *
     * @param string $ownerId 所有者 ID
     * @param string $ownerType 所有者类型：'user' 或 'anonymous'
     * @param string $keyword 概念关键字
     * @return array 新增后的收藏项数据
     */
    public function addTyped($ownerId, $ownerType, $keyword, $sourceType = 'home', $pathId = null, $itemId = null) {
        $existingFavorite = $this->findByOwner($ownerId, $ownerType, $keyword, $sourceType);
        if ($existingFavorite !== null) {
            return $existingFavorite;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO favorites (owner_id, owner_type, keyword, source_type, path_id, item_id)
             VALUES (:owner_id, :owner_type, :keyword, :source_type, :path_id, :item_id)'
        );
        $stmt->execute([
            'owner_id'    => $ownerId,
            'owner_type'  => $ownerType,
            'keyword'     => $keyword,
            'source_type' => $sourceType,
            'path_id'     => $pathId,
            'item_id'     => $itemId
        ]);

        $createdFavorite = $this->findByOwner($ownerId, $ownerType, $keyword, $sourceType);
        if ($createdFavorite === null) {
            throw new RuntimeException('收藏创建成功后未能重新读取记录');
        }

        return $createdFavorite;
    }

    /**
     * 取消收藏（带所有者类型）。
     *
     * @param string $ownerId 所有者 ID
     * @param string $ownerType 所有者类型
     * @param string $keyword 概念关键字
     * @return bool 是否实际删除了记录
     */
    public function removeTyped($ownerId, $ownerType, $keyword, $sourceType = 'home') {
        $stmt = $this->pdo->prepare(
            'DELETE FROM favorites
             WHERE owner_id = :owner_id
               AND owner_type = :owner_type
               AND keyword = :keyword
               AND source_type = :source_type'
        );
        $stmt->execute([
            'owner_id'    => $ownerId,
            'owner_type'  => $ownerType,
            'keyword'     => $keyword,
            'source_type' => $sourceType
        ]);

        return $stmt->rowCount() > 0;
    }
}
