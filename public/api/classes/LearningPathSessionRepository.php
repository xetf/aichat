<?php
/**
 * @file LearningPathSessionRepository.php
 * @brief 学习规划草稿/会话仓储 — 自动保存对话历史，便于关闭后恢复
 *
 * 字段：
 *   - id, user_id, mode, source_path_id, title
 *   - messages_json（[{role,content}]）
 *   - path_data_json（最近一次 AI 给出的方案，可空）
 *   - status：draft / confirmed / abandoned
 *   - created_at, updated_at
 */

require_once __DIR__ . '/../bootstrap.php';

class LearningPathSessionRepository {
    /** @var PDO */
    private $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
        $this->ensureTable();
    }

    /**
     * 兜底建表（即便迁移未跑也可工作）
     */
    private function ensureTable(): void {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_path_sessions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                mode TEXT NOT NULL DEFAULT 'standard',
                source_path_id INTEGER DEFAULT NULL,
                title TEXT DEFAULT NULL,
                messages_json TEXT NOT NULL DEFAULT '[]',
                path_data_json TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'draft',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )
        ");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_lps_user_status_updated ON learning_path_sessions(user_id, status, updated_at)");
        $this->pdo->exec("CREATE INDEX IF NOT EXISTS idx_lps_user_mode ON learning_path_sessions(user_id, mode)");
    }

    /**
     * 创建一个空草稿（首次成功对话后才创建，避免空记录）
     */
    public function createDraft(int $userId, string $mode, ?int $sourcePathId, ?string $title = null): int {
        $now = $this->nowText();
        $stmt = $this->pdo->prepare("
            INSERT INTO learning_path_sessions
                (user_id, mode, source_path_id, title, messages_json, path_data_json, status, created_at, updated_at)
            VALUES
                (:user_id, :mode, :spid, :title, '[]', NULL, 'draft', :ct, :ut)
        ");
        $stmt->execute([
            ':user_id' => $userId,
            ':mode'    => $this->normalizeMode($mode),
            ':spid'    => $sourcePathId ? $sourcePathId : null,
            ':title'   => $title,
            ':ct'      => $now,
            ':ut'      => $now,
        ]);
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * 替换整段对话历史 + path_data。
     * 调用方语义：每轮 AI 成功后，把"完整历史"和"最新方案"写入。
     */
    public function updateMessagesAndPath(int $sessionId, int $userId, array $messages, $pathData, ?string $title = null): bool {
        $now = $this->nowText();
        $sql = "UPDATE learning_path_sessions
                SET messages_json = :msgs,
                    path_data_json = :pd,
                    " . ($title !== null ? "title = COALESCE(NULLIF(:title, ''), title)," : "") . "
                    updated_at = :ut,
                    status = 'draft'
                WHERE id = :id AND user_id = :user_id";

        $params = [
            ':msgs'    => json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':pd'      => $pathData === null ? null : json_encode($pathData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':ut'      => $now,
            ':id'      => $sessionId,
            ':user_id' => $userId,
        ];
        if ($title !== null) {
            $params[':title'] = $title;
        }

        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute($params);
    }

    public function markConfirmed(int $sessionId, int $userId): bool {
        $stmt = $this->pdo->prepare("
            UPDATE learning_path_sessions
            SET status = 'confirmed', updated_at = :ut
            WHERE id = :id AND user_id = :user_id
        ");
        return $stmt->execute([
            ':ut'      => $this->nowText(),
            ':id'      => $sessionId,
            ':user_id' => $userId,
        ]);
    }

    /**
     * 真删除（用户主动删除草稿历史）
     */
    public function delete(int $sessionId, int $userId): bool {
        $stmt = $this->pdo->prepare("
            DELETE FROM learning_path_sessions
            WHERE id = :id AND user_id = :user_id
        ");
        $stmt->execute([
            ':id'      => $sessionId,
            ':user_id' => $userId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * 列出当前用户所有 draft 状态的草稿，按更新时间倒序。
     * 顺便懒清理该用户超过 7 天未动的草稿，避免不限制增长。
     */
    public function listDrafts(int $userId, int $limit = 20, int $expireDays = 7): array {
        // 懒清理：在查询前先删过期草稿（不依赖外部 cron）
        if ($expireDays > 0) {
            $this->cleanupExpired($userId, $expireDays);
        }

        $stmt = $this->pdo->prepare("
            SELECT id, user_id, mode, source_path_id, title,
                   messages_json, path_data_json, status, created_at, updated_at
            FROM learning_path_sessions
            WHERE user_id = :user_id AND status = 'draft'
            ORDER BY updated_at DESC
            LIMIT :limit
        ");
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'hydrate'], $rows);
    }

    /**
     * 删除超过 N 天未更新的 draft 状态草稿（不动 confirmed / abandoned 记录）。
     * 返回实际删除条数。
     */
    public function cleanupExpired(int $userId, int $days = 7): int {
        if ($days <= 0) {
            return 0;
        }
        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);
        $stmt = $this->pdo->prepare("
            DELETE FROM learning_path_sessions
            WHERE user_id = :user_id
              AND status = 'draft'
              AND updated_at < :threshold
        ");
        $stmt->execute([
            ':user_id'   => $userId,
            ':threshold' => $threshold,
        ]);
        return $stmt->rowCount();
    }

    public function getDraft(int $sessionId, int $userId): ?array {
        $stmt = $this->pdo->prepare("
            SELECT id, user_id, mode, source_path_id, title,
                   messages_json, path_data_json, status, created_at, updated_at
            FROM learning_path_sessions
            WHERE id = :id AND user_id = :user_id
        ");
        $stmt->execute([
            ':id'      => $sessionId,
            ':user_id' => $userId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    /**
     * 解析 JSON 字段并补上摘要供前端展示
     */
    private function hydrate(array $row): array {
        $messages = [];
        if (!empty($row['messages_json'])) {
            $decoded = json_decode($row['messages_json'], true);
            if (is_array($decoded)) {
                $messages = $decoded;
            }
        }

        $pathData = null;
        if (!empty($row['path_data_json'])) {
            $decoded = json_decode($row['path_data_json'], true);
            if (is_array($decoded)) {
                $pathData = $decoded;
            }
        }

        $title = $row['title'];
        if (!$title) {
            $title = $this->deriveTitle($messages, $pathData);
        }

        $preview = $this->derivePreview($messages);
        $lastAiReply = $this->deriveLastAiReply($messages);
        $pathTitle = $this->derivePathTitle($pathData);
        $messageCount = count($messages);
        $daysIdle = $this->computeDaysIdle($row['updated_at']);

        return [
            'id'             => (int)$row['id'],
            'mode'           => $row['mode'],
            'source_path_id' => $row['source_path_id'] !== null ? (int)$row['source_path_id'] : null,
            'title'          => $title,
            'preview'        => $preview,
            'last_ai_reply'  => $lastAiReply,
            'path_title'     => $pathTitle,
            'message_count'  => $messageCount,
            'has_path_data'  => $pathData !== null,
            'days_idle'      => $daysIdle,
            'messages'       => $messages,
            'path_data'      => $pathData,
            'status'         => $row['status'],
            'created_at'     => $row['created_at'],
            'updated_at'     => $row['updated_at'],
        ];
    }

    private function deriveTitle(array $messages, $pathData): string {
        // 主标题优先用"用户最早的诉求"，方便与单独展示的 path_title 区分
        foreach ($messages as $msg) {
            if (($msg['role'] ?? '') === 'user') {
                $text = trim((string)($msg['content'] ?? ''));
                if ($text !== '') {
                    return mb_substr($text, 0, 40);
                }
            }
        }
        if (is_array($pathData) && !empty($pathData['title'])) {
            return mb_substr((string)$pathData['title'], 0, 40);
        }
        return '未命名草稿';
    }

    private function derivePreview(array $messages): string {
        $lastUser = '';
        foreach ($messages as $msg) {
            if (($msg['role'] ?? '') === 'user') {
                $lastUser = trim((string)($msg['content'] ?? ''));
            }
        }
        return mb_substr($lastUser, 0, 80);
    }

    /**
     * 提取最后一条 AI 回复作为预览，去掉 path_json 标签/裸 JSON
     */
    private function deriveLastAiReply(array $messages): string {
        $lastAi = '';
        foreach ($messages as $msg) {
            if (($msg['role'] ?? '') === 'assistant') {
                $lastAi = (string)($msg['content'] ?? '');
            }
        }
        if ($lastAi === '') {
            return '';
        }
        $clean = preg_replace('/<path_json>[\s\S]*?<\/path_json>/iu', '', $lastAi);
        $clean = preg_replace('/\[\s*\{[\s\S]*?"keyword"[\s\S]*?\}\s*\]/u', '', (string)$clean);
        $clean = trim((string)$clean);
        return mb_substr($clean, 0, 120);
    }

    private function derivePathTitle($pathData): string {
        if (is_array($pathData) && !empty($pathData['title'])) {
            return mb_substr((string)$pathData['title'], 0, 40);
        }
        return '';
    }

    private function computeDaysIdle(?string $updatedAt): int {
        if (!$updatedAt) {
            return 0;
        }
        $ts = strtotime($updatedAt);
        if ($ts === false) {
            return 0;
        }
        $diff = time() - $ts;
        return max(0, (int)floor($diff / 86400));
    }

    private function normalizeMode(string $mode): string {
        return $mode === 'ultra_detail' ? 'ultra_detail' : 'standard';
    }

    private function nowText(): string {
        return date('Y-m-d H:i:s');
    }
}
