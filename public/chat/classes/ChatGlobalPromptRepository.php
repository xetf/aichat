<?php

class ChatGlobalPromptRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function countGroupedByUser(int $userId): array {
        $stmt = $this->pdo->prepare("SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN enabled = 1 THEN 1 ELSE 0 END) AS enabled
            FROM chat_global_system_prompts
            WHERE user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: ['total' => 0, 'enabled' => 0];
    }

    public function listByUser(int $userId, int $limit = 100): array {
        $limit = max(1, min($limit, 200));
        $stmt = $this->pdo->prepare("SELECT id, user_id, title, content, enabled, sort_order, created_at, updated_at
            FROM chat_global_system_prompts
            WHERE user_id = :user_id AND deleted_at IS NULL
            ORDER BY sort_order ASC, id ASC
            LIMIT {$limit}");
        $stmt->execute([':user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function listEnabledForContext(int $userId, int $limit = 20): array {
        $limit = max(1, min($limit, 50));
        $stmt = $this->pdo->prepare("SELECT id, title, content, sort_order
            FROM chat_global_system_prompts
            WHERE user_id = :user_id AND enabled = 1 AND deleted_at IS NULL
            ORDER BY sort_order ASC, id ASC
            LIMIT {$limit}");
        $stmt->execute([':user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function create(int $userId, string $title, string $content, bool $enabled = true): array {
        $title = $this->normalizeTitle($title);
        $content = $this->normalizeContent($content);
        $now = app_now();
        $sortOrder = $this->nextSortOrder($userId);
        $stmt = $this->pdo->prepare("INSERT INTO chat_global_system_prompts
            (user_id, title, content, enabled, sort_order, created_at, updated_at)
            VALUES (:user_id, :title, :content, :enabled, :sort_order, :created_at, :updated_at)");
        $stmt->execute([
            ':user_id' => $userId,
            ':title' => $title,
            ':content' => $content,
            ':enabled' => $enabled ? 1 : 0,
            ':sort_order' => $sortOrder,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return $this->findForUser((int)$this->pdo->lastInsertId(), $userId) ?: [];
    }

    public function update(int $id, int $userId, array $fields): ?array {
        $sets = [];
        $params = [':id' => $id, ':user_id' => $userId, ':updated_at' => app_now()];

        if (array_key_exists('title', $fields)) {
            $sets[] = 'title = :title';
            $params[':title'] = $this->normalizeTitle((string)$fields['title']);
        }
        if (array_key_exists('content', $fields)) {
            $sets[] = 'content = :content';
            $params[':content'] = $this->normalizeContent((string)$fields['content']);
        }
        if (array_key_exists('enabled', $fields)) {
            $sets[] = 'enabled = :enabled';
            $params[':enabled'] = !empty($fields['enabled']) ? 1 : 0;
        }
        if (array_key_exists('sort_order', $fields)) {
            $sets[] = 'sort_order = :sort_order';
            $params[':sort_order'] = max(0, min(1000000, (int)$fields['sort_order']));
        }

        if (empty($sets)) {
            return $this->findForUser($id, $userId);
        }

        $sets[] = 'updated_at = :updated_at';
        $stmt = $this->pdo->prepare('UPDATE chat_global_system_prompts SET ' . implode(', ', $sets) . ' WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL');
        $stmt->execute($params);
        return $this->findForUser($id, $userId);
    }

    public function softDelete(int $id, int $userId): bool {
        $now = app_now();
        $stmt = $this->pdo->prepare("UPDATE chat_global_system_prompts
            SET deleted_at = :deleted_at, updated_at = :updated_at
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([
            ':deleted_at' => $now,
            ':updated_at' => $now,
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function findForUser(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT id, user_id, title, content, enabled, sort_order, created_at, updated_at
            FROM chat_global_system_prompts
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL
            LIMIT 1");
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function nextSortOrder(int $userId): int {
        $stmt = $this->pdo->prepare("SELECT COALESCE(MAX(sort_order), 0) + 10
            FROM chat_global_system_prompts
            WHERE user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([':user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    }

    private function normalizeTitle(string $title): string {
        $title = trim($title);
        $length = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
        if ($length > 80) {
            throw new InvalidArgumentException('全局提示词名称不能超过 80 个字符');
        }
        return $title;
    }

    private function normalizeContent(string $content): string {
        $content = trim($content);
        $length = function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);
        if ($content === '' || $length > 4000) {
            throw new InvalidArgumentException('全局提示词内容不能为空且不能超过 4000 个字符');
        }
        return $content;
    }
}
