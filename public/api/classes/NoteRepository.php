<?php
/**
 * @file NoteRepository.php
 * @brief 学习笔记数据仓储层。负责 user_notes 表的增删查改操作。
 *        支持已登录用户(user_id+owner_type='user') / 匿名用户(client_id+owner_type='anonymous') 双模式。
 * @author Marx-Nexus Team
 * @version 1.0.0
 */

require_once __DIR__ . '/../bootstrap.php';

class NoteRepository {
    /** @var PDO 数据库连接 */
    private $pdo;

    /**
     * 构造函数
     *
     * @param PDO $pdo 已建立好的 PDO 连接
     */
    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * 获取某用户对某概念的笔记（单条）
     *
     * @param string      $ownerId   用户ID 或 匿名客户端ID
     * @param string      $ownerType 所有者类型: 'user' | 'anonymous'
     * @param string      $keyword   概念关键字
     * @return array|null 笔记数据（含 id, keyword, note_content, updated_at），无则返回 null
     */
    public function findByOwnerAndKeyword($ownerId, $ownerType, $keyword) {
        if ($ownerType === 'user') {
            $sql = "SELECT id, keyword, note_content, updated_at, created_at
                    FROM user_notes
                    WHERE user_id = :owner_id AND owner_type = 'user' AND keyword = :keyword
                    LIMIT 1";
        } else {
            $sql = "SELECT id, keyword, note_content, updated_at, created_at
                    FROM user_notes
                    WHERE client_id = :owner_id AND owner_type = 'anonymous' AND keyword = :keyword
                    LIMIT 1";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'owner_id' => $ownerId,
            'keyword'  => $keyword
        ]);

        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    }

    /**
     * 获取某用户的所有笔记列表（按更新时间倒序）
     *
     * @param string $ownerId   用户ID 或 匿名客户端ID
     * @param string $ownerType 所有者类型: 'user' | 'anonymous'
     * @param int    $limit     返回条数上限
     * @param int    $offset    偏移量
     * @return array 笔记数组
     */
    public function listByOwner($ownerId, $ownerType = 'anonymous', $limit = 50, $offset = 0) {
        if ($ownerType === 'user') {
            $sql = "SELECT id, keyword, note_content, updated_at, created_at
                    FROM user_notes
                    WHERE user_id = :owner_id AND owner_type = 'user'
                    ORDER BY updated_at DESC
                    LIMIT :limit OFFSET :offset";
        } else {
            $sql = "SELECT id, keyword, note_content, updated_at, created_at
                    FROM user_notes
                    WHERE client_id = :owner_id AND owner_type = 'anonymous'
                    ORDER BY updated_at DESC
                    LIMIT :limit OFFSET :offset";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'owner_id' => $ownerId,
            'limit'    => $limit,
            'offset'   => $offset
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 保存（新增或更新）笔记。
     * 同一用户对同一概念只有一条笔记，已存在则更新内容，不存在则新建。
     *
     * @param string $ownerId      用户ID 或 匿名客户端ID
     * @param string $ownerType    所有者类型: 'user' | 'anonymous'
     * @param string $keyword      概念关键字
     * @param string $noteContent  笔记内容（纯文本）
     * @return array 保存后的笔记数据
     */
    public function save($ownerId, $ownerType, $keyword, $noteContent) {
        $keyword = trim($keyword);

        // 先查询是否已有笔记
        $existing = $this->findByOwnerAndKeyword($ownerId, $ownerType, $keyword);

        if ($existing !== null) {
            // 已有 → 更新
            return $this->updateExisting($existing['id'], $noteContent);
        }

        // 没有 → 新建
        return $this->insertNew($ownerId, $ownerType, $keyword, $noteContent);
    }

    /**
     * 删除某条笔记
     *
     * @param int    $noteId    笔记记录 ID
     * @param string $ownerId   所有者 ID
     * @param string $ownerType 所有者类型: 'user' | 'anonymous'
     * @return bool 是否实际删除了记录
     */
    public function remove($noteId, $ownerId, $ownerType = 'anonymous') {
        if ($ownerType === 'user') {
            $sql = "DELETE FROM user_notes WHERE id = :id AND user_id = :owner_id AND owner_type = 'user'";
        } else {
            $sql = "DELETE FROM user_notes WHERE id = :id AND client_id = :owner_id AND owner_type = 'anonymous'";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'id'       => $noteId,
            'owner_id' => $ownerId
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * 统计某用户的笔记总数
     *
     * @param string $ownerId   所有者 ID
     * @param string $ownerType 所有者类型
     * @return int 笔记数量
     */
    public function countByOwner($ownerId, $ownerType = 'anonymous') {
        if ($ownerType === 'user') {
            $sql = "SELECT COUNT(*) as cnt FROM user_notes WHERE user_id = :owner_id AND owner_type = 'user'";
        } else {
            $sql = "SELECT COUNT(*) as cnt FROM user_notes WHERE client_id = :owner_id AND owner_type = 'anonymous'";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['owner_id' => $ownerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * 迁移匿名笔记到用户账号（登录后调用）
     *
     * @param string $clientId 匿名设备 ID
     * @param int    $userId   登录用户 ID
     * @return int 迁移的记录数
     */
    public function migrateAnonymousToUser($clientId, $userId) {
        // 查询该匿名用户的所有笔记
        $stmt = $this->pdo->prepare(
            "SELECT keyword, note_content, created_at, updated_at
             FROM user_notes
             WHERE client_id = ? AND owner_type = 'anonymous'"
        );
        $stmt->execute([$clientId]);
        $anonymousNotes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($anonymousNotes)) {
            return 0;
        }

        $migratedCount = 0;
        $upsertStmt = $this->pdo->prepare(
            "INSERT INTO user_notes (user_id, owner_type, keyword, note_content, created_at, updated_at)
             VALUES (?, 'user', ?, ?, ?, ?)"
        );

        foreach ($anonymousNotes as $note) {
            // 检查目标用户是否已有该概念的笔记
            $existing = $this->findByOwnerAndKeyword((string)$userId, 'user', $note['keyword']);

            if ($existing !== null) {
                // 目标已有：仅当匿名笔记更新的话才覆盖
                if (strtotime($note['updated_at']) > strtotime($existing['updated_at'])) {
                    $this->updateExisting($existing['id'], $note['note_content']);
                    $migratedCount++;
                }
                // 否则跳过，保留目标用户已有的（更新的）笔记
            } else {
                // 目标没有 → 直接迁移
                try {
                    $upsertStmt->execute([
                        $userId,
                        $note['keyword'],
                        $note['note_content'],
                        $note['created_at'],
                        $note['updated_at']
                    ]);
                    $migratedCount++;
                } catch (PDOException $e) {
                    AppLogger::error('NOTES_MIGRATE_FAIL', [
                        'error'   => $e->getMessage(),
                        'keyword' => $note['keyword']
                    ]);
                }
            }
        }

        // 删除已迁移的匿名记录
        $this->pdo->prepare(
            "DELETE FROM user_notes WHERE client_id = ? AND owner_type = 'anonymous'"
        )->execute([$clientId]);

        return $migratedCount;
    }

    // ---- 内部方法 ----

    /**
     * 更新已有笔记内容
     *
     * @param int    $noteId      笔记 ID
     * @param string $noteContent 新笔记内容
     * @return array 更新后的笔记数据
     */
    private function updateExisting($noteId, $noteContent) {
        $stmt = $this->pdo->prepare(
            "UPDATE user_notes SET note_content = :content, updated_at = :now WHERE id = :id"
        );
        $stmt->execute([
            'content' => $noteContent,
            'id'      => $noteId,
            ':now'    => app_now(),
        ]);

        // 重新读取返回最新数据
        $stmt = $this->pdo->prepare(
            "SELECT id, keyword, note_content, updated_at, created_at FROM user_notes WHERE id = :id"
        );
        $stmt->execute(['id' => $noteId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$result) {
            throw new RuntimeException('笔记更新成功后未能重新读取记录');
        }

        return $result;
    }

    /**
     * 插入新笔记
     *
     * @param string $ownerId      所有者 ID
     * @param string $ownerType    所有者类型
     * @param string $keyword      概念关键字
     * @param string $noteContent  笔记内容
     * @return array 新建后的笔记数据
     */
    private function insertNew($ownerId, $ownerType, $keyword, $noteContent) {
        $now = app_now();
        if ($ownerType === 'user') {
            $sql = "INSERT INTO user_notes (user_id, owner_type, keyword, note_content, created_at, updated_at)
                    VALUES (:owner_id, 'user', :keyword, :content, :now, :now2)";
        } else {
            $sql = "INSERT INTO user_notes (client_id, owner_type, keyword, note_content, created_at, updated_at)
                    VALUES (:owner_id, 'anonymous', :keyword, :content, :now, :now2)";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'owner_id' => $ownerId,
            'keyword'  => $keyword,
            'content'  => $noteContent,
            ':now'     => $now,
            ':now2'    => $now,
        ]);

        // 重新读取返回完整数据
        return $this->findByOwnerAndKeyword($ownerId, $ownerType, $keyword);
    }
}
