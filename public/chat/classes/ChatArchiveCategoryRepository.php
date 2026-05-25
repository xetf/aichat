<?php

class ChatArchiveCategoryRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function listByUser(int $userId): array {
        $stmt = $this->pdo->prepare('SELECT id, user_id, name, created_at, updated_at FROM chat_archive_categories WHERE user_id = :user_id ORDER BY name ASC, id ASC');
        $stmt->execute([':user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function findForUser(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare('SELECT id, user_id, name, created_at, updated_at FROM chat_archive_categories WHERE id = :id AND user_id = :user_id LIMIT 1');
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function create(int $userId, string $name): array {
        $name = $this->normalizeName($name);
        $this->ensureUniqueName($userId, $name);
        $now = app_now();
        $stmt = $this->pdo->prepare('INSERT INTO chat_archive_categories (user_id, name, created_at, updated_at) VALUES (:user_id, :name, :created_at, :updated_at)');
        $stmt->execute([
            ':user_id' => $userId,
            ':name' => $name,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return $this->findForUser((int)$this->pdo->lastInsertId(), $userId);
    }

    public function update(int $id, int $userId, string $name): ?array {
        $name = $this->normalizeName($name);
        $this->ensureUniqueName($userId, $name, $id);
        $stmt = $this->pdo->prepare('UPDATE chat_archive_categories SET name = :name, updated_at = :updated_at WHERE id = :id AND user_id = :user_id');
        $stmt->execute([
            ':name' => $name,
            ':updated_at' => app_now(),
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $this->findForUser($id, $userId);
    }

    public function deleteIfEmpty(int $id, int $userId): bool {
        if ($this->countArchivedConversations($id, $userId) > 0) {
            throw new RuntimeException('分类中还有会话，请先移动或恢复这些会话');
        }
        $stmt = $this->pdo->prepare('DELETE FROM chat_archive_categories WHERE id = :id AND user_id = :user_id');
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function countArchivedConversations(int $id, int $userId): int {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM chat_conversations WHERE user_id = :user_id AND archived = 1 AND archive_category_id = :id AND deleted_at IS NULL');
        $stmt->execute([':user_id' => $userId, ':id' => $id]);
        return (int)$stmt->fetchColumn();
    }

    private function normalizeName(string $name): string {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if ($name === '') {
            throw new InvalidArgumentException('分类名称不能为空');
        }
        if ((function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name)) > 40) {
            throw new InvalidArgumentException('分类名称不能超过 40 个字符');
        }
        if ($name === '未分类') {
            throw new InvalidArgumentException('未分类为系统默认分类，请使用其他名称');
        }
        return $name;
    }

    private function ensureUniqueName(int $userId, string $name, int $excludeId = 0): void {
        $sql = 'SELECT id FROM chat_archive_categories WHERE user_id = :user_id AND name = :name';
        $params = [':user_id' => $userId, ':name' => $name];
        if ($excludeId > 0) {
            $sql .= ' AND id <> :exclude_id';
            $params[':exclude_id'] = $excludeId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
            throw new InvalidArgumentException('同名分类已存在');
        }
    }
}
