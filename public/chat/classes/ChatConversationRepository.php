<?php

class ChatConversationRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function listByUser(int $userId): array {
        $stmt = $this->pdo->prepare("SELECT id, user_id, title, system_prompt, summary, summary_message_id, summary_covered_start_at, summary_covered_end_at, summary_updated_at, last_auto_memory_message_id, memory_enabled, pinned, archived, archive_category_id, created_at, updated_at
            FROM chat_conversations
            WHERE user_id = :user_id AND deleted_at IS NULL AND archived = 0
            ORDER BY pinned DESC, updated_at DESC, id DESC
            LIMIT 100");
        $stmt->execute([':user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function listArchivedByUser(int $userId, ?int $categoryId = null): array {
        $sql = "SELECT id, user_id, title, system_prompt, summary, summary_message_id, summary_covered_start_at, summary_covered_end_at, summary_updated_at, last_auto_memory_message_id, memory_enabled, pinned, archived, archive_category_id, created_at, updated_at
            FROM chat_conversations
            WHERE user_id = :user_id AND deleted_at IS NULL AND archived = 1";
        $params = [':user_id' => $userId];
        if ($categoryId !== null) {
            $sql .= ' AND archive_category_id = :archive_category_id';
            $params[':archive_category_id'] = max(0, $categoryId);
        }
        $sql .= ' ORDER BY updated_at DESC, id DESC LIMIT 200';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function create(int $userId, string $title = '新对话', string $systemPrompt = ''): array {
        $now = app_now();
        $title = trim($title) !== '' ? trim($title) : '新对话';
        $stmt = $this->pdo->prepare("INSERT INTO chat_conversations (user_id, title, system_prompt, memory_enabled, created_at, updated_at)
            VALUES (:user_id, :title, :system_prompt, 1, :created_at, :updated_at)");
        $stmt->execute([
            ':user_id' => $userId,
            ':title' => $title,
            ':system_prompt' => $systemPrompt,
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return $this->findForUser((int)$this->pdo->lastInsertId(), $userId);
    }

    public function findForUser(int $id, int $userId, bool $includeDeleted = false): ?array {
        $sql = "SELECT id, user_id, title, system_prompt, summary, summary_message_id, summary_covered_start_at, summary_covered_end_at, summary_updated_at, last_auto_memory_message_id, memory_enabled, pinned, archived, archive_category_id, deleted_at, created_at, updated_at
            FROM chat_conversations
            WHERE id = :id AND user_id = :user_id";
        if (!$includeDeleted) {
            $sql .= " AND deleted_at IS NULL";
        }
        $sql .= " LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function update(int $id, int $userId, array $fields): ?array {
        $allowed = ['title', 'system_prompt', 'memory_enabled', 'pinned', 'archived', 'archive_category_id'];
        $sets = [];
        $params = [':id' => $id, ':user_id' => $userId, ':updated_at' => app_now()];

        foreach ($allowed as $field) {
            if (!array_key_exists($field, $fields)) {
                continue;
            }
            $sets[] = $field . ' = :' . $field;
            if (in_array($field, ['memory_enabled', 'pinned', 'archived'], true)) {
                $params[':' . $field] = !empty($fields[$field]) ? 1 : 0;
            } elseif ($field === 'archive_category_id') {
                $params[':' . $field] = max(0, (int)$fields[$field]);
            } else {
                $params[':' . $field] = trim((string)$fields[$field]);
            }
        }
        if (array_key_exists('archived', $fields) && empty($fields['archived']) && !array_key_exists('archive_category_id', $fields)) {
            $sets[] = 'archive_category_id = :archive_category_id';
            $params[':archive_category_id'] = 0;
        }

        if (empty($sets)) {
            return $this->findForUser($id, $userId);
        }

        $sets[] = 'updated_at = :updated_at';
        $stmt = $this->pdo->prepare('UPDATE chat_conversations SET ' . implode(', ', $sets) . ' WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL');
        $stmt->execute($params);
        return $this->findForUser($id, $userId);
    }

    public function softDelete(int $id, int $userId): bool {
        $stmt = $this->pdo->prepare("UPDATE chat_conversations SET deleted_at = :deleted_at, updated_at = :updated_at
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $now = app_now();
        $stmt->execute([':deleted_at' => $now, ':updated_at' => $now, ':id' => $id, ':user_id' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function touch(int $id, int $userId): void {
        $stmt = $this->pdo->prepare("UPDATE chat_conversations SET updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([':updated_at' => app_now(), ':id' => $id, ':user_id' => $userId]);
    }

    public function updateTitleFromFirstMessage(int $id, int $userId, string $content): ?array {
        $title = self::makeTitleFromContent($content);
        $stmt = $this->pdo->prepare("UPDATE chat_conversations SET title = :title, updated_at = :updated_at
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([':title' => $title, ':updated_at' => app_now(), ':id' => $id, ':user_id' => $userId]);
        return $this->findForUser($id, $userId);
    }

    /**
     * 推进「自动记忆扫描」游标到指定消息 ID（取扫描批次最后一条）。
     * 静默处理：找不到行不报错。
     */
    public function updateLastAutoMemoryMessageId(int $id, int $userId, int $messageId): void {
        $stmt = $this->pdo->prepare("UPDATE chat_conversations SET last_auto_memory_message_id = :cursor, updated_at = :updated_at
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([
            ':cursor' => max(0, $messageId),
            ':updated_at' => app_now(),
            ':id' => $id,
            ':user_id' => $userId,
        ]);
    }

    public function updateSummary(int $id, int $userId, string $summary, int $summaryMessageId, ?string $coveredStartAt = null, ?string $coveredEndAt = null): ?array {
        $stmt = $this->pdo->prepare("UPDATE chat_conversations SET summary = :summary, summary_message_id = :summary_message_id, summary_covered_start_at = :summary_covered_start_at, summary_covered_end_at = :summary_covered_end_at, summary_updated_at = :summary_updated_at, updated_at = :updated_at
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $now = app_now();
        $stmt->execute([
            ':summary' => $summary,
            ':summary_message_id' => $summaryMessageId,
            ':summary_covered_start_at' => $coveredStartAt,
            ':summary_covered_end_at' => $coveredEndAt,
            ':summary_updated_at' => $now,
            ':updated_at' => $now,
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $this->findForUser($id, $userId);
    }

    public static function makeTitleFromContent(string $content): string {
        $normalized = trim(preg_replace('/\s+/u', '', $content) ?? '');
        if ($normalized === '') {
            return '新对话';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($normalized, 0, 5, 'UTF-8');
        }
        return substr($normalized, 0, 15);
    }
}
