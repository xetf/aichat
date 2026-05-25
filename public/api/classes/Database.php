<?php
/**
 * @file Database.php
 * @brief PDO封装类，负责SQLite连接、预处理查询、防SQL注入。
 *        提供概念CRUD和追问日志管理的全量数据库操作。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @note 所有查询必须使用prepare+execute，禁止字符串拼接
 * 
 * @example
 * require_once 'config.php';
 * require_once 'classes/Database.php';
 * $db = Database::getInstance();
 * $data = $db->queryConcept('商品');
 */

require_once __DIR__ . '/../config.php';

/**
 * 数据库路径（从环境变量读取）
 */
if (!defined('DB_PATH')) {
    define('DB_PATH', AppConfig::path('DB_PATH', APP_PRIVATE_ROOT . '/data/marx_nexus.db'));
}

class Database {
    /** @var PDO|null PDO连接实例 */
    private static $instance = null;

    /** @var PDO 活跃的PDO连接 */
    private $pdo;

    /**
     * 私有构造函数，防止外部直接实例化
     * 初始化PDO连接并设置错误模式为异常抛出
     */
    private function __construct() {
        // 从环境变量获取数据库路径（兼容旧常量）
        $dbPath = defined('DB_PATH') ? DB_PATH : AppConfig::path('DB_PATH', APP_PRIVATE_ROOT . '/data/marx_nexus.db');

        // 确保数据库目录存在
        $dbDir = dirname($dbPath);
        if (!is_dir($dbDir)) {
            if (!mkdir($dbDir, 0755, true)) {
                throw new RuntimeException('无法创建数据库目录: ' . $dbDir);
            }
        }
        
        // 检查数据库文件是否存在（如果不存在，init_db.php需要被运行）
        if (!file_exists($dbPath)) {
            throw new RuntimeException('数据库文件不存在: ' . $dbPath . '，请先运行 php api/init_db.php 初始化数据库');
        }

        try {
            $this->pdo = new PDO(
                'sqlite:' . $dbPath,
                null,
                null,
                [
                    // 异常模式：SQL错误抛出PDOException
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    // 返回关联数组
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    // 禁用模拟预处理（确保使用真正的预处理语句）
                    PDO::ATTR_EMULATE_PREPARES => false,
                    // SQLite写入超时等待5秒，防止并发锁死
                    PDO::ATTR_TIMEOUT => 5,
                    // 持久化连接
                    PDO::ATTR_PERSISTENT => false
                ]
            );
            
            // 启用SQLite WAL模式提高并发读写性能
            $this->pdo->exec('PRAGMA journal_mode=WAL');
            // 设置 busy_timeout 5秒
            $this->pdo->exec('PRAGMA busy_timeout=5000');
            // 启用外键约束
            $this->pdo->exec('PRAGMA foreign_keys=ON');
        } catch (PDOException $exception) {
            throw new RuntimeException('数据库连接失败: ' . $exception->getMessage());
        }
    }

    /**
     * 单例模式获取Database实例
     * 
     * @return Database 全局唯一的Database实例
     * 
     * @example
     * $db = Database::getInstance();
     */
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * 查询指定概念的数据
     * 使用PDO预处理语句防止SQL注入
     * 
     * @param string $keyword 概念名称（如"商品"）
     * @return array|null 概念数据数组，未找到返回null
     * 
     * @example
     * $data = $db->queryConcept('商品');
     * if ($data) { echo $data['base_explanation']; }
     */
    public function queryConcept($keyword) {
        $stmt = $this->pdo->prepare(
            'SELECT keyword, base_explanation, deep_explanation, branches_json FROM concept_nodes WHERE keyword = :keyword'
        );
        $stmt->execute(['keyword' => $keyword]);
        $result = $stmt->fetch();

        return $result ?: null;
    }

    /**
     * 插入新概念到数据库
     * 如果概念已存在会抛出异常（keyword有UNIQUE约束）
     * 
     * @param string $keyword 概念名称
     * @param string $baseExplanation 基础释义（学术定义）
     * @param string $branchesJson 分支方向的JSON字符串
     * @return bool 插入成功返回true
     * 
     * @example
     * $db->insertConcept('商品', '商品是用来交换的劳动产品...', '[{"direction_name":"..."}]');
     */
    public function insertConcept($keyword, $baseExplanation, $branchesJson) {
        $stmt = $this->pdo->prepare(
            'INSERT INTO concept_nodes (keyword, base_explanation, branches_json) VALUES (:keyword, :base_explanation, :branches_json)'
        );
        return $stmt->execute([
            'keyword' => $keyword,
            'base_explanation' => $baseExplanation,
            'branches_json' => $branchesJson
        ]);
    }

    /**
     * 更新指定概念的深度解析文本
     * 仅在首次点击深度解析时调用
     * 
     * @param string $keyword 概念名称
     * @param string $deepExplanation 通俗大白话深度解析
     * @return bool 更新成功返回true
     * 
     * @example
     * $db->updateDeepExplanation('剩余价值', '打个比方，你开炸鸡店...');
     */
    public function updateDeepExplanation($keyword, $deepExplanation) {
        $stmt = $this->pdo->prepare(
            'UPDATE concept_nodes SET deep_explanation = :deep_explanation WHERE keyword = :keyword'
        );
        return $stmt->execute([
            'keyword' => $keyword,
            'deep_explanation' => $deepExplanation
        ]);
    }

    /**
     * 统计指定用户在某概念下的追问次数
     * 用于追问上限拦截（按用户隔离，避免不同用户互相占用配额）
     *
     * @param string   $keyword 概念名称
     * @param int|null $userId  当前登录用户 ID；为 null 时退化为全局计数（仅为向下兼容保留）
     * @return int 该用户在该概念下提问的次数
     *
     * @example
     * $count = $db->countUserQNAS('商品', $userId);
     * if ($qnaLimit > 0 && $count >= $qnaLimit) { /* 拦截 */ /* }
     */
    public function countUserQNAS($keyword, $userId = null, $chainSignature = null) {
        if ($userId !== null && $chainSignature !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) as count FROM qna_logs
                 WHERE keyword = :keyword AND role = :role
                   AND user_id = :uid AND chain_signature = :sig'
            );
            $stmt->execute([
                'keyword' => $keyword,
                'role'    => 'user',
                'uid'     => (int) $userId,
                'sig'     => (string) $chainSignature,
            ]);
        } elseif ($userId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) as count FROM qna_logs
                 WHERE keyword = :keyword AND role = :role AND user_id = :uid'
            );
            $stmt->execute([
                'keyword' => $keyword,
                'role'    => 'user',
                'uid'     => (int) $userId,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) as count FROM qna_logs WHERE keyword = :keyword AND role = :role'
            );
            $stmt->execute([
                'keyword' => $keyword,
                'role'    => 'user',
            ]);
        }
        $result = $stmt->fetch();
        return (int) $result['count'];
    }

    /**
     * 插入一条对话记录到追问日志表
     * 记录用户提问或AI回复
     *
     * @param string   $keyword 概念名称
     * @param string   $role 角色（'user' 或 'assistant'）
     * @param string   $content 对话内容
     * @param int|null $userId 归属用户 ID（用于按用户隔离统计）；允许为 null 以兼容旧调用点
     * @return bool 插入成功返回true
     *
     * @example
     * $db->insertQNARecord('商品', 'user', '那鸡腿算什么？', $userId);
     */
    public function insertQNARecord($keyword, $role, $content, $userId = null, $chainSignature = '', $reasoningContent = '') {
        $stmt = $this->pdo->prepare(
            'INSERT INTO qna_logs (keyword, role, content, user_id, chain_signature, reasoning_content)
             VALUES (:keyword, :role, :content, :uid, :sig, :reasoning)'
        );
        return $stmt->execute([
            'keyword'   => $keyword,
            'role'      => $role,
            'content'   => $content,
            'uid'       => $userId !== null ? (int) $userId : null,
            'sig'       => (string) $chainSignature,
            'reasoning' => (string) $reasoningContent,
        ]);
    }

    /**
     * 获取指定概念的对话历史
     * 用于追问模式下的上下文记忆拼接
     *
     * @param string   $keyword 概念名称
     * @param int|null $userId  当前登录用户 ID；为 null 时返回全部历史（兼容）
     * @return array 对话历史数组，每项包含 role 和 content
     *
     * @example
     * $history = $db->getQNAHistory('商品', $userId);
     */
    public function getQNAHistory($keyword, $userId = null, $chainSignature = null) {
        if ($userId !== null && $chainSignature !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT role, content, reasoning_content FROM qna_logs
                 WHERE keyword = :keyword AND user_id = :uid AND chain_signature = :sig
                 ORDER BY id ASC'
            );
            $stmt->execute([
                'keyword' => $keyword,
                'uid'     => (int) $userId,
                'sig'     => (string) $chainSignature,
            ]);
        } elseif ($userId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT role, content, reasoning_content FROM qna_logs
                 WHERE keyword = :keyword AND user_id = :uid
                 ORDER BY id ASC'
            );
            $stmt->execute([
                'keyword' => $keyword,
                'uid'     => (int) $userId,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT role, content, reasoning_content FROM qna_logs WHERE keyword = :keyword ORDER BY id ASC'
            );
            $stmt->execute(['keyword' => $keyword]);
        }
        return $stmt->fetchAll();
    }

    /**
     * 获取PDO连接实例（供高级使用）
     *
     * @return PDO PDO连接实例
     *
     * @example
     * $pdo = $db->getPDO();
     * $pdo->exec('DELETE FROM concept_nodes WHERE ...');
     */
    public function getPDO() {
        return $this->pdo;
    }

    /**
     * 统计今日AI生成的概念数（用于每日限额检查）
     */
    public function countTodayAIConceptCreations(): int {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM concept_nodes cn
            LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
            WHERE date(cn.created_at) = :today
              AND COALESCE(cm.source, 'manual') = 'ai_realtime'
        ");
        $stmt->execute([':today' => app_today()]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * 统计今日追问消息数（不限用户）
     */
    public function countTodayUserQNA(): int {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM qna_logs WHERE role = 'user' AND date(created_at) = :today"
        );
        $stmt->execute([':today' => app_today()]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * 设置概念元数据状态
     */
    public function setConceptMetadata(string $keyword, string $status, string $source): void {
        $now = app_now();
        $stmt = $this->pdo->prepare("
            INSERT INTO concept_metadata (keyword, status, source, updated_at)
            VALUES (:k, :s, :so, :now)
            ON CONFLICT(keyword) DO UPDATE SET status=:s2, source=:so2, updated_at=:now2
        ");
        $stmt->execute([
            ':k' => $keyword, ':s' => $status, ':so' => $source,
            ':s2' => $status, ':so2' => $source,
            ':now' => $now, ':now2' => $now,
        ]);
    }
}
