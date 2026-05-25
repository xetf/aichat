<?php

class ChatMessageRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function listByConversation(int $conversationId, int $userId, int $limit = 50, int $beforeId = 0): array {
        $limit = max(1, min($limit, 500));
        $sql = "SELECT " . $this->selectColumns('m') . "
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND " . $this->visibleMessageSql('m');
        $params = [':conversation_id' => $conversationId, ':user_id' => $userId];

        if ($beforeId > 0) {
            $before = $this->find($beforeId, $userId);
            $beforeSortOrder = $before ? (float)($before['sort_order'] ?? 0) : 0.0;
            $sql .= " AND m.sort_order < :sort_order";
            $params[':sort_order'] = $beforeSortOrder;
        }

        $sql .= " ORDER BY m.sort_order DESC, m.id DESC LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return $this->hydrateList(array_reverse($rows), $conversationId, $userId);
    }

    public function listAfterMessage(int $conversationId, int $userId, int $afterId, int $limit = 50): array {
        $limit = max(1, min($limit, 500));
        $after = $this->findVisibleInConversationRow($afterId, $conversationId, $userId);
        if ($after === null) {
            return [
                'messages' => [],
                'has_more_after' => false,
            ];
        }
        $sortOrder = (float)($after['sort_order'] ?? 0);
        $queryLimit = $limit + 1;
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns('m') . "
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND " . $this->visibleMessageSql('m') . "
                AND (m.sort_order > :sort_order OR (m.sort_order = :sort_order AND m.id > :after_id))
            ORDER BY m.sort_order ASC, m.id ASC
            LIMIT {$queryLimit}");
        $stmt->execute([
            ':conversation_id' => $conversationId,
            ':user_id' => $userId,
            ':sort_order' => $sortOrder,
            ':after_id' => $afterId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }
        return [
            'messages' => $this->hydrateList($rows, $conversationId, $userId),
            'has_more_after' => $hasMore,
        ];
    }

    public function listAroundMessage(int $conversationId, int $userId, int $anchorId, int $beforeLimit = 25, int $afterLimit = 25): ?array {
        $beforeLimit = max(0, min($beforeLimit, 200));
        $afterLimit = max(0, min($afterLimit, 200));
        $anchor = $this->findVisibleInConversationRow($anchorId, $conversationId, $userId);
        if ($anchor === null) {
            return null;
        }

        $sortOrder = (float)($anchor['sort_order'] ?? 0);
        $beforeRows = [];
        $afterRows = [];
        $hasMoreBefore = false;
        $hasMoreAfter = false;

        if ($beforeLimit > 0) {
            $queryLimit = $beforeLimit + 1;
            $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns('m') . "
                FROM chat_messages m
                WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND " . $this->visibleMessageSql('m') . "
                    AND (m.sort_order < :sort_order OR (m.sort_order = :sort_order AND m.id < :anchor_id))
                ORDER BY m.sort_order DESC, m.id DESC
                LIMIT {$queryLimit}");
            $stmt->execute([
                ':conversation_id' => $conversationId,
                ':user_id' => $userId,
                ':sort_order' => $sortOrder,
                ':anchor_id' => $anchorId,
            ]);
            $beforeRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $hasMoreBefore = count($beforeRows) > $beforeLimit;
            if ($hasMoreBefore) {
                $beforeRows = array_slice($beforeRows, 0, $beforeLimit);
            }
            $beforeRows = array_reverse($beforeRows);
        }

        if ($afterLimit > 0) {
            $queryLimit = $afterLimit + 1;
            $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns('m') . "
                FROM chat_messages m
                WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND " . $this->visibleMessageSql('m') . "
                    AND (m.sort_order > :sort_order OR (m.sort_order = :sort_order AND m.id > :anchor_id))
                ORDER BY m.sort_order ASC, m.id ASC
                LIMIT {$queryLimit}");
            $stmt->execute([
                ':conversation_id' => $conversationId,
                ':user_id' => $userId,
                ':sort_order' => $sortOrder,
                ':anchor_id' => $anchorId,
            ]);
            $afterRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $hasMoreAfter = count($afterRows) > $afterLimit;
            if ($hasMoreAfter) {
                $afterRows = array_slice($afterRows, 0, $afterLimit);
            }
        }

        $rows = array_merge($beforeRows, [$anchor], $afterRows);
        return [
            'messages' => $this->hydrateList($rows, $conversationId, $userId),
            'has_more_before' => $hasMoreBefore,
            'has_more_after' => $hasMoreAfter,
            'anchor_message_id' => $anchorId,
        ];
    }

    public function countByConversation(int $conversationId, int $userId): int {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND " . $this->visibleMessageSql('m'));
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    }

    public function listRecentForContext(int $conversationId, int $userId, int $limit = 20): array {
        $limit = max(1, min($limit, 50));
        $stmt = $this->pdo->prepare("SELECT m.id, m.role, m.content, m.status, m.created_at
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND " . $this->visibleMessageSql('m') . " AND m.role IN ('user', 'assistant') AND m.status = 'completed'
            ORDER BY m.sort_order DESC, m.id DESC
            LIMIT {$limit}");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId]);
        return array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function searchByUser(int $userId, string $query, int $limit = 20, int $page = 1, bool $includeArchived = true): array {
        $query = $this->normalizeSearchQuery($query);
        $terms = $this->searchTerms($query);
        if ($query === '' || empty($terms)) {
            return [
                'results' => [],
                'has_more' => false,
                'page' => max(1, $page),
                'per_page' => max(1, min($limit, 50)),
                'query' => $query,
                'terms' => [],
            ];
        }

        $limit = max(1, min($limit, 50));
        $page = max(1, min($page, 500));
        $offset = ($page - 1) * $limit;
        $queryLimit = $limit + 1;
        $params = [
            ':user_id' => $userId,
            ':phrase_like' => '%' . $this->escapeLike($query) . '%',
        ];
        $whereTerms = [];
        foreach ($terms as $index => $term) {
            $param = ':term_' . $index;
            $whereTerms[] = "m.content LIKE {$param} ESCAPE '\\' COLLATE NOCASE";
            $params[$param] = '%' . $this->escapeLike($term) . '%';
        }

        $sql = "SELECT
                m.id AS message_id,
                m.conversation_id,
                m.role,
                m.content,
                m.status,
                m.created_at AS message_created_at,
                m.updated_at AS message_updated_at,
                c.title AS conversation_title,
                c.archived AS conversation_archived,
                c.archive_category_id AS archive_category_id,
                c.updated_at AS conversation_updated_at
            FROM chat_messages m
            INNER JOIN chat_conversations c ON c.id = m.conversation_id AND c.user_id = m.user_id
            WHERE m.user_id = :user_id
                AND c.deleted_at IS NULL
                AND " . ($includeArchived ? '1 = 1' : 'c.archived = 0') . "
                AND " . $this->visibleMessageSql('m') . "
                AND m.role IN ('user', 'assistant')
                AND m.content <> ''
                AND (" . implode(' AND ', $whereTerms) . ")
            ORDER BY
                CASE WHEN m.content LIKE :phrase_like ESCAPE '\\' COLLATE NOCASE THEN 0 ELSE 1 END ASC,
                m.updated_at DESC,
                m.id DESC
            LIMIT {$queryLimit} OFFSET {$offset}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }

        $results = [];
        foreach ($rows as $row) {
            $content = (string)($row['content'] ?? '');
            $results[] = [
                'conversation_id' => (int)$row['conversation_id'],
                'conversation_title' => (string)($row['conversation_title'] ?? ''),
                'conversation_archived' => !empty($row['conversation_archived']),
                'archive_category_id' => (int)($row['archive_category_id'] ?? 0),
                'conversation_updated_at' => (string)($row['conversation_updated_at'] ?? ''),
                'message_id' => (int)$row['message_id'],
                'message_role' => (string)($row['role'] ?? ''),
                'message_status' => (string)($row['status'] ?? ''),
                'message_created_at' => (string)($row['message_created_at'] ?? ''),
                'message_updated_at' => (string)($row['message_updated_at'] ?? ''),
                'snippet' => $this->makeSearchSnippet($content, $query, $terms),
                'matched_terms' => $terms,
            ];
        }

        return [
            'results' => $results,
            'has_more' => $hasMore,
            'page' => $page,
            'per_page' => $limit,
            'query' => $query,
            'terms' => $terms,
        ];
    }

    public function listRecentForContextBeforeMessage(int $conversationId, int $userId, int $beforeMessageId, int $limit = 20): array {
        $before = $this->find($beforeMessageId, $userId);
        $sortOrder = $before ? (float)($before['sort_order'] ?? 0) : 0.0;
        return $this->listRecentForContextBeforeSortOrder($conversationId, $userId, $sortOrder, $limit);
    }

    public function listRecentForContextBeforeSortOrder(int $conversationId, int $userId, float $beforeSortOrder, int $limit = 20): array {
        $limit = max(1, min($limit, 50));
        $stmt = $this->pdo->prepare("SELECT m.id, m.role, m.content, m.status, m.created_at
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND m.sort_order < :sort_order AND " . $this->visibleMessageSql('m') . " AND m.role IN ('user', 'assistant') AND m.status = 'completed'
            ORDER BY m.sort_order DESC, m.id DESC
            LIMIT {$limit}");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId, ':sort_order' => $beforeSortOrder]);
        return array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function listCompletedForSummary(int $conversationId, int $userId, int $afterMessageId = 0, int $limit = 200): array {
        $limit = max(1, min($limit, 500));
        $stmt = $this->pdo->prepare("SELECT m.id, m.role, m.content, m.created_at
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND m.id > :after_id AND " . $this->visibleMessageSql('m') . " AND m.role IN ('user', 'assistant') AND m.status = 'completed'
            ORDER BY m.sort_order ASC, m.id ASC
            LIMIT {$limit}");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId, ':after_id' => $afterMessageId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function add(int $conversationId, int $userId, string $role, string $content, string $status = 'completed', string $reasoningContent = '', array $metadata = [], array $attachments = [], array $fields = []): array {
        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT INTO chat_messages
            (conversation_id, user_id, role, content, reasoning_content, status, token_count, metadata, attachments, version_group_id, version_index, is_active_version, parent_user_message_id, sort_order, created_at, updated_at)
            VALUES (:conversation_id, :user_id, :role, :content, :reasoning_content, :status, :token_count, :metadata, :attachments, :version_group_id, :version_index, :is_active_version, :parent_user_message_id, :sort_order, :created_at, :updated_at)");
        $stmt->execute([
            ':conversation_id' => $conversationId,
            ':user_id' => $userId,
            ':role' => $role,
            ':content' => $content,
            ':reasoning_content' => $reasoningContent,
            ':status' => $status,
            ':token_count' => $this->estimateTokens($content),
            ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':attachments' => json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':version_group_id' => max(0, (int)($fields['version_group_id'] ?? 0)),
            ':version_index' => max(1, (int)($fields['version_index'] ?? 1)),
            ':is_active_version' => !empty($fields['is_active_version']) ? 1 : 1,
            ':parent_user_message_id' => max(0, (int)($fields['parent_user_message_id'] ?? 0)),
            ':sort_order' => (float)($fields['sort_order'] ?? 0),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $updates = [];
        $params = [':id' => $id, ':user_id' => $userId];
        if (empty($fields['version_group_id'])) {
            $updates[] = 'version_group_id = :version_group_id';
            $params[':version_group_id'] = $id;
        }
        if (empty($fields['sort_order'])) {
            $updates[] = 'sort_order = :sort_order';
            $params[':sort_order'] = $id * 10;
        }
        if (!empty($updates)) {
            $this->pdo->prepare('UPDATE chat_messages SET ' . implode(', ', $updates) . ' WHERE id = :id AND user_id = :user_id')->execute($params);
        }
        return $this->find($id, $userId);
    }

    public function createEditedUserVersion(int $messageId, int $userId, string $content, array $attachments = [], array $metadata = []): ?array {
        $target = $this->findUserMessage($messageId, $userId);
        if ($target === null) {
            return null;
        }
        $this->pairNextAssistantForUser($target);
        $groupId = (int)($target['version_group_id'] ?: $target['id']);
        $versionIndex = $this->nextVersionIndex((int)$target['conversation_id'], $userId, $groupId);
        $this->pdo->prepare("UPDATE chat_messages SET is_active_version = 0, updated_at = :updated_at WHERE user_id = :user_id AND conversation_id = :conversation_id AND role = 'user' AND version_group_id = :group_id AND deleted_at IS NULL")
            ->execute([':updated_at' => app_now(), ':user_id' => $userId, ':conversation_id' => (int)$target['conversation_id'], ':group_id' => $groupId]);
        $metadata['edited_from_message_id'] = (int)$target['id'];
        return $this->add((int)$target['conversation_id'], $userId, 'user', $content, 'completed', '', $metadata, $attachments, [
            'version_group_id' => $groupId,
            'version_index' => $versionIndex,
            'is_active_version' => 1,
            'sort_order' => (float)$target['sort_order'],
        ]);
    }

    public function switchUserVersion(int $messageId, int $userId, string $direction = 'next', int $versionIndex = 0): ?array {
        $message = $this->findUserMessage($messageId, $userId);
        if ($message === null) {
            return null;
        }
        $groupId = (int)($message['version_group_id'] ?: $message['id']);
        $versions = $this->listUserVersions((int)$message['conversation_id'], $userId, $groupId);
        if (empty($versions)) {
            return null;
        }
        $currentIndex = 0;
        foreach ($versions as $i => $version) {
            if (!empty($version['is_active_version'])) {
                $currentIndex = $i;
                break;
            }
        }
        $target = null;
        if ($versionIndex > 0) {
            foreach ($versions as $version) {
                if ((int)$version['version_index'] === $versionIndex) {
                    $target = $version;
                    break;
                }
            }
        } else {
            $nextIndex = $direction === 'prev' ? $currentIndex - 1 : $currentIndex + 1;
            if ($nextIndex < 0) {
                $nextIndex = count($versions) - 1;
            }
            if ($nextIndex >= count($versions)) {
                $nextIndex = 0;
            }
            $target = $versions[$nextIndex] ?? null;
        }
        if ($target === null) {
            return null;
        }
        $now = app_now();
        $this->pdo->prepare("UPDATE chat_messages SET is_active_version = 0, updated_at = :updated_at WHERE user_id = :user_id AND conversation_id = :conversation_id AND role = 'user' AND version_group_id = :group_id AND deleted_at IS NULL")
            ->execute([':updated_at' => $now, ':user_id' => $userId, ':conversation_id' => (int)$message['conversation_id'], ':group_id' => $groupId]);
        $this->pdo->prepare("UPDATE chat_messages SET is_active_version = 1, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND role = 'user' AND deleted_at IS NULL")
            ->execute([':updated_at' => $now, ':id' => (int)$target['id'], ':user_id' => $userId]);
        return $this->find((int)$target['id'], $userId);
    }

    public function softDeleteMessage(int $id, int $userId, bool $withAssistant = false): ?array {
        $message = $this->find($id, $userId);
        if ($message === null) {
            return null;
        }
        $now = app_now();
        $pairedAssistant = (($message['role'] ?? '') === 'user') ? $this->findPairedAssistant((int)$message['id'], $userId) : null;
        $this->pdo->prepare("UPDATE chat_messages SET deleted_at = :deleted_at, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL")
            ->execute([':deleted_at' => $now, ':updated_at' => $now, ':id' => $id, ':user_id' => $userId]);
        if (($message['role'] ?? '') === 'user') {
            if ($withAssistant && $pairedAssistant !== null) {
                $this->pdo->prepare("UPDATE chat_messages SET deleted_at = :deleted_at, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL")
                    ->execute([':deleted_at' => $now, ':updated_at' => $now, ':id' => (int)$pairedAssistant['id'], ':user_id' => $userId]);
            } elseif ($pairedAssistant !== null) {
                $this->pdo->prepare("UPDATE chat_messages SET parent_user_message_id = 0, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND role = 'assistant' AND deleted_at IS NULL")
                    ->execute([':updated_at' => $now, ':id' => (int)$pairedAssistant['id'], ':user_id' => $userId]);
            }
            if (!empty($message['is_active_version'])) {
                $replacement = $this->findReplacementUserVersion($message);
                if ($replacement !== null) {
                    $this->switchUserVersion((int)$replacement['id'], $userId, 'next', (int)$replacement['version_index']);
                }
            }
        }
        return $message;
    }

    public function updateAssistant(int $id, int $userId, string $content, string $status, string $reasoningContent = '', array $metadata = [], ?array $attachments = null): ?array {
        // attachments=null 表示不修改（流式递增保存中频繁调用，不要覆写附件）。
        if ($attachments === null) {
            $stmt = $this->pdo->prepare("UPDATE chat_messages SET content = :content, reasoning_content = :reasoning_content, status = :status,
                    token_count = :token_count, metadata = :metadata, updated_at = :updated_at
                WHERE id = :id AND user_id = :user_id AND role = 'assistant' AND deleted_at IS NULL");
            $stmt->execute([
                ':content' => $content,
                ':reasoning_content' => $reasoningContent,
                ':status' => $status,
                ':token_count' => $this->estimateTokens($content),
                ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':updated_at' => app_now(),
                ':id' => $id,
                ':user_id' => $userId,
            ]);
        } else {
            $stmt = $this->pdo->prepare("UPDATE chat_messages SET content = :content, reasoning_content = :reasoning_content, status = :status,
                    token_count = :token_count, metadata = :metadata, attachments = :attachments, updated_at = :updated_at
                WHERE id = :id AND user_id = :user_id AND role = 'assistant' AND deleted_at IS NULL");
            $stmt->execute([
                ':content' => $content,
                ':reasoning_content' => $reasoningContent,
                ':status' => $status,
                ':token_count' => $this->estimateTokens($content),
                ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':attachments' => json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':updated_at' => app_now(),
                ':id' => $id,
                ':user_id' => $userId,
            ]);
        }
        return $this->find($id, $userId);
    }

    public function updateAttachments(int $id, int $userId, array $attachments): ?array {
        $stmt = $this->pdo->prepare("UPDATE chat_messages SET attachments = :attachments, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([
            ':attachments' => json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':updated_at' => app_now(),
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $this->find($id, $userId);
    }

    public function updateMetadata(int $id, int $userId, array $metadata): ?array {
        $stmt = $this->pdo->prepare("UPDATE chat_messages SET metadata = :metadata, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([
            ':metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':updated_at' => app_now(),
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $this->find($id, $userId);
    }

    public function withVersionInfo(array $message): array {
        if (($message['role'] ?? '') !== 'user') {
            return $message;
        }
        $groupId = (int)($message['version_group_id'] ?: $message['id']);
        $versions = $this->listUserVersions((int)$message['conversation_id'], (int)$message['user_id'], $groupId);
        $message['version_total'] = count($versions);
        $message['versions'] = array_map(function (array $version): array {
            return [
                'id' => (int)$version['id'],
                'index' => (int)$version['version_index'],
                'active' => !empty($version['is_active_version']),
            ];
        }, $versions);
        return $message;
    }

    public function countUserMessages(int $conversationId, int $userId): int {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM chat_messages WHERE conversation_id = :conversation_id AND user_id = :user_id AND role = 'user' AND deleted_at IS NULL");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId]);
        return (int)$stmt->fetchColumn();
    }

    public function findLastAssistant(int $conversationId, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns('m') . "
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND m.role = 'assistant' AND " . $this->visibleMessageSql('m') . "
            ORDER BY m.sort_order DESC, m.id DESC
            LIMIT 1");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function findLastUserMessage(int $conversationId, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns('m') . "
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND m.role = 'user' AND " . $this->visibleMessageSql('m') . "
            ORDER BY m.sort_order DESC, m.id DESC
            LIMIT 1");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function findPreviousUserMessage(int $conversationId, int $userId, int $beforeMessageId): ?array {
        $before = $this->find($beforeMessageId, $userId);
        $sortOrder = $before ? (float)($before['sort_order'] ?? 0) : 0.0;
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns('m') . "
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND m.role = 'user' AND m.sort_order < :sort_order AND " . $this->visibleMessageSql('m') . "
            ORDER BY m.sort_order DESC, m.id DESC
            LIMIT 1");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId, ':sort_order' => $sortOrder]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function deleteAssistant(int $id, int $userId): void {
        $stmt = $this->pdo->prepare("UPDATE chat_messages SET deleted_at = :deleted_at, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND role = 'assistant' AND deleted_at IS NULL");
        $stmt->execute([':deleted_at' => app_now(), ':updated_at' => app_now(), ':id' => $id, ':user_id' => $userId]);
    }

    public function updateStatus(int $id, int $userId, string $status): ?array {
        $stmt = $this->pdo->prepare("UPDATE chat_messages SET status = :status, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL");
        $stmt->execute([':status' => $status, ':updated_at' => app_now(), ':id' => $id, ':user_id' => $userId]);
        return $this->find($id, $userId);
    }

    public function find(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns() . "
            FROM chat_messages
            WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL
            LIMIT 1");
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function findUserMessage(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns() . "
            FROM chat_messages
            WHERE id = :id AND user_id = :user_id AND role = 'user' AND deleted_at IS NULL
            LIMIT 1");
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function findManyForUser(array $ids, int $userId): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function (int $id): bool {
            return $id > 0;
        })));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns() . " FROM chat_messages WHERE user_id = ? AND deleted_at IS NULL AND id IN ({$placeholders}) ORDER BY sort_order ASC, id ASC");
        $stmt->execute(array_merge([$userId], $ids));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map([$this, 'hydrate'], $rows);
    }

    private function findPairedAssistant(int $userMessageId, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns() . "
            FROM chat_messages
            WHERE parent_user_message_id = :user_message_id AND user_id = :user_id AND role = 'assistant' AND deleted_at IS NULL
            ORDER BY sort_order ASC, id ASC
            LIMIT 1");
        $stmt->execute([':user_message_id' => $userMessageId, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $this->hydrate($row);
        }
        $userMessage = $this->find($userMessageId, $userId);
        if ($userMessage === null) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns('m') . "
            FROM chat_messages m
            WHERE m.conversation_id = :conversation_id AND m.user_id = :user_id AND m.role = 'assistant' AND m.deleted_at IS NULL AND m.sort_order > :sort_order
            ORDER BY m.sort_order ASC, m.id ASC
            LIMIT 1");
        $stmt->execute([':conversation_id' => (int)$userMessage['conversation_id'], ':user_id' => $userId, ':sort_order' => (float)$userMessage['sort_order']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    private function pairNextAssistantForUser(array $userMessage): void {
        $assistant = $this->findPairedAssistant((int)$userMessage['id'], (int)$userMessage['user_id']);
        if ($assistant === null || (int)($assistant['parent_user_message_id'] ?? 0) > 0) {
            return;
        }
        $stmt = $this->pdo->prepare("UPDATE chat_messages SET parent_user_message_id = :parent_user_message_id, updated_at = :updated_at WHERE id = :id AND user_id = :user_id AND role = 'assistant' AND deleted_at IS NULL");
        $stmt->execute([
            ':parent_user_message_id' => (int)$userMessage['id'],
            ':updated_at' => app_now(),
            ':id' => (int)$assistant['id'],
            ':user_id' => (int)$userMessage['user_id'],
        ]);
    }

    private function nextVersionIndex(int $conversationId, int $userId, int $groupId): int {
        $stmt = $this->pdo->prepare("SELECT COALESCE(MAX(version_index), 0) + 1 FROM chat_messages WHERE conversation_id = :conversation_id AND user_id = :user_id AND role = 'user' AND version_group_id = :group_id");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId, ':group_id' => $groupId]);
        return max(1, (int)$stmt->fetchColumn());
    }

    private function listUserVersions(int $conversationId, int $userId, int $groupId): array {
        $stmt = $this->pdo->prepare("SELECT id, version_group_id, version_index, is_active_version, content FROM chat_messages WHERE conversation_id = :conversation_id AND user_id = :user_id AND role = 'user' AND version_group_id = :group_id AND deleted_at IS NULL ORDER BY version_index ASC, id ASC");
        $stmt->execute([':conversation_id' => $conversationId, ':user_id' => $userId, ':group_id' => $groupId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function findReplacementUserVersion(array $message): ?array {
        $groupId = (int)($message['version_group_id'] ?: $message['id']);
        $versions = $this->listUserVersions((int)$message['conversation_id'], (int)$message['user_id'], $groupId);
        if (empty($versions)) {
            return null;
        }
        return $versions[count($versions) - 1];
    }

    private function findVisibleInConversationRow(int $messageId, int $conversationId, int $userId): ?array {
        $stmt = $this->pdo->prepare("SELECT " . $this->selectColumns('m') . "
            FROM chat_messages m
            WHERE m.id = :id AND m.conversation_id = :conversation_id AND m.user_id = :user_id AND " . $this->visibleMessageSql('m') . "
            LIMIT 1");
        $stmt->execute([
            ':id' => $messageId,
            ':conversation_id' => $conversationId,
            ':user_id' => $userId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function normalizeSearchQuery(string $query): string {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        if ($query === '') {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($query, 0, 120, 'UTF-8');
        }
        return substr($query, 0, 360);
    }

    private function searchTerms(string $query): array {
        $parts = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = [];
        foreach ($parts as $part) {
            $part = trim((string)$part);
            if ($part === '') {
                continue;
            }
            $length = function_exists('mb_strlen') ? mb_strlen($part, 'UTF-8') : strlen($part);
            if ($length > 80) {
                $part = function_exists('mb_substr') ? mb_substr($part, 0, 80, 'UTF-8') : substr($part, 0, 240);
            }
            $terms[$part] = true;
        }
        return array_keys($terms);
    }

    private function escapeLike(string $value): string {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function makeSearchSnippet(string $content, string $query, array $terms): string {
        $text = preg_replace('/<file\b[^>]*>[\s\S]*?<\/file>/iu', ' ', $content) ?? $content;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return '';
        }

        $needle = $query;
        if ($needle === '' || $this->mbStripos($text, $needle) === false) {
            $needle = '';
            foreach ($terms as $term) {
                if ($this->mbStripos($text, $term) !== false) {
                    $needle = $term;
                    break;
                }
            }
        }

        $position = $needle !== '' ? $this->mbStripos($text, $needle) : 0;
        if ($position === false) {
            $position = 0;
        }
        $length = $this->mbLen($text);
        $start = max(0, (int)$position - 42);
        $max = 120;
        if ($start + $max > $length) {
            $start = max(0, $length - $max);
        }
        $snippet = $this->mbSubstr($text, $start, $max);
        if ($start > 0) {
            $snippet = '...' . $snippet;
        }
        if ($start + $max < $length) {
            $snippet .= '...';
        }
        return $snippet;
    }

    private function mbStripos(string $haystack, string $needle) {
        if ($needle === '') {
            return 0;
        }
        if (function_exists('mb_stripos')) {
            return mb_stripos($haystack, $needle, 0, 'UTF-8');
        }
        return stripos($haystack, $needle);
    }

    private function mbLen(string $text): int {
        return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
    }

    private function mbSubstr(string $text, int $start, int $length): string {
        if (function_exists('mb_substr')) {
            return mb_substr($text, $start, $length, 'UTF-8');
        }
        return substr($text, $start, $length);
    }

    private function hydrateList(array $rows, int $conversationId, int $userId): array {
        $messages = array_map([$this, 'hydrate'], $rows);
        $groups = [];
        foreach ($messages as $message) {
            if (($message['role'] ?? '') === 'user') {
                $groups[(int)($message['version_group_id'] ?: $message['id'])] = true;
            }
        }
        if (empty($groups)) {
            return $messages;
        }
        $groupIds = array_keys($groups);
        $placeholders = implode(',', array_fill(0, count($groupIds), '?'));
        $stmt = $this->pdo->prepare("SELECT id, version_group_id, version_index, is_active_version FROM chat_messages WHERE conversation_id = ? AND user_id = ? AND role = 'user' AND deleted_at IS NULL AND version_group_id IN ({$placeholders}) ORDER BY version_index ASC, id ASC");
        $stmt->execute(array_merge([$conversationId, $userId], $groupIds));
        $versionsByGroup = [];
        foreach (($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
            $groupId = (int)$row['version_group_id'];
            $versionsByGroup[$groupId][] = [
                'id' => (int)$row['id'],
                'index' => (int)$row['version_index'],
                'active' => !empty($row['is_active_version']),
            ];
        }
        foreach ($messages as &$message) {
            if (($message['role'] ?? '') !== 'user') {
                continue;
            }
            $groupId = (int)($message['version_group_id'] ?: $message['id']);
            $versions = $versionsByGroup[$groupId] ?? [];
            $message['version_total'] = count($versions);
            $message['versions'] = $versions;
        }
        unset($message);
        return $messages;
    }

    private function hydrate(array $row): array {
        if (isset($row['attachments'])) {
            $decoded = json_decode((string)$row['attachments'], true);
            $row['attachments'] = is_array($decoded) ? $decoded : [];
        } else {
            $row['attachments'] = [];
        }
        if (isset($row['metadata'])) {
            $decoded = json_decode((string)$row['metadata'], true);
            $row['metadata'] = is_array($decoded) ? $decoded : [];
        } else {
            $row['metadata'] = [];
        }
        foreach (['id', 'conversation_id', 'user_id', 'token_count', 'version_group_id', 'version_index', 'is_active_version', 'parent_user_message_id'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int)$row[$key];
            }
        }
        if (isset($row['sort_order'])) {
            $row['sort_order'] = (float)$row['sort_order'];
        }
        $row['version_total'] = 1;
        $row['versions'] = [];
        if (!empty($row['metadata']['references']) && is_array($row['metadata']['references'])) {
            $row['references'] = $row['metadata']['references'];
        }
        if (!empty($row['metadata']['reasoning_status_only'])) {
            $row['reasoning_status_only'] = true;
            $row['reasoning_status'] = (string)($row['metadata']['reasoning_status'] ?? 'done');
        }
        if (!empty($row['metadata']['tool_steps']) && is_array($row['metadata']['tool_steps'])) {
            $row['tool_steps'] = $row['metadata']['tool_steps'];
        }
        if (!empty($row['metadata']['agent_trace']) && is_array($row['metadata']['agent_trace'])) {
            $row['agent_trace'] = $row['metadata']['agent_trace'];
        }
        return $row;
    }

    private function visibleMessageSql(string $alias): string {
        return "{$alias}.deleted_at IS NULL AND (({$alias}.role = 'user' AND {$alias}.is_active_version = 1) OR ({$alias}.role <> 'user' AND ({$alias}.parent_user_message_id = 0 OR EXISTS (SELECT 1 FROM chat_messages u WHERE u.id = {$alias}.parent_user_message_id AND u.user_id = {$alias}.user_id AND u.deleted_at IS NULL AND u.is_active_version = 1))))";
    }

    private function selectColumns(string $alias = ''): string {
        $prefix = $alias !== '' ? $alias . '.' : '';
        return $prefix . 'id, ' . $prefix . 'conversation_id, ' . $prefix . 'user_id, ' . $prefix . 'role, ' . $prefix . 'content, ' . $prefix . 'reasoning_content, ' . $prefix . 'status, ' . $prefix . 'token_count, ' . $prefix . 'metadata, ' . $prefix . 'attachments, ' . $prefix . 'version_group_id, ' . $prefix . 'version_index, ' . $prefix . 'is_active_version, ' . $prefix . 'parent_user_message_id, ' . $prefix . 'sort_order, ' . $prefix . 'deleted_at, ' . $prefix . 'created_at, ' . $prefix . 'updated_at';
    }

    private function estimateTokens(string $content): int {
        $length = function_exists('mb_strlen') ? mb_strlen($content, 'UTF-8') : strlen($content);
        return max(1, (int)ceil($length / 2));
    }
}
