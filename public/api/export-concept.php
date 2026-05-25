<?php
/**
 * @file export-concept.php
 * @brief 接口：导出某概念笔记为 Markdown（普通链路 / 学习路径双模式）
 * @version 1.1.0
 *
 * 双模式：
 *   A. 普通链路模式（默认）：?concept=xxx&chain=a,b
 *      → 从 user_concept_paths + qna_logs 取数据。
 *   B. 学习路径模式：?path_id=N&item_id=M
 *      → 从 learning_concepts + learning_qna_logs 取数据。
 *
 * 共同：拼成带 YAML front-matter 的 Markdown，以附件形式下发给浏览器。
 *
 * @method GET
 * @param string $_GET['concept']  普通模式必填
 * @param string $_GET['chain']    普通模式可选（逗号分隔前序链路）
 * @param int    $_GET['path_id']  学习路径模式必填
 * @param int    $_GET['item_id']  学习路径模式必填
 * @return text/markdown 附件流；若未登录/参数错误/无数据则返回 JSON 错误。
 *
 * @example GET /api/export-concept.php?concept=剩余价值&chain=商品,价值
 * @example GET /api/export-concept.php?path_id=12&item_id=34
 */

require_once __DIR__ . '/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Client-Id');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/classes/SessionManager.php';
SessionManager::start();
if (SessionManager::getUserId() === null) {
    http_response_code(401);
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/ChainSignature.php';
require_once __DIR__ . '/classes/UserConceptPathRepository.php';
require_once __DIR__ . '/classes/LearningConceptRepository.php';

try {
    $userId = (int) SessionManager::getUserId();
    $pdo    = Database::getInstance()->getPDO();

    // 学习路径模式：path_id + item_id 同时给出时优先识别
    $pathId = isset($_GET['path_id']) ? (int) $_GET['path_id'] : 0;
    $itemId = isset($_GET['item_id']) ? (int) $_GET['item_id'] : 0;
    if ($pathId > 0 && $itemId > 0) {
        handleLearningExport($pdo, $userId, $pathId, $itemId);
        exit;
    }

    // 普通链路模式
    $conceptName = isset($_GET['concept']) ? trim($_GET['concept']) : '';
    if ($conceptName === '') {
        Response::error('VALIDATION_FAILED', '概念名称不能为空', 400);
        exit;
    }

    $rawChain = $_GET['chain'] ?? '';
    $chainArr = ChainSignature::fromRequest($rawChain); // 前序节点（不含末端）
    $sig      = ChainSignature::compute($chainArr);

    $repo = new UserConceptPathRepository($pdo);

    // 2. 拉取该 (user, keyword, chain) 下的概念视图
    $pathRow = $repo->find($userId, $conceptName, $sig);
    if ($pathRow === null) {
        Response::error('CONCEPT_NOT_FOUND', '未找到此概念在当前链路下的数据，请先探索或触发深度解析', 404);
        exit;
    }

    $fullChain = UserConceptPathRepository::decodeChain($pathRow); // 含末端自身
    $baseExplanation = (string) ($pathRow['base_explanation'] ?? '');
    $deepExplanation = (string) ($pathRow['deep_explanation'] ?? '');
    $branchesJson    = $pathRow['branches_json'] ?? '[]';
    $branches        = json_decode($branchesJson, true);
    if (!is_array($branches)) $branches = [];

    // 3. 拉取 QnA 历史（按链路隔离，含时间戳）
    $stmt = $pdo->prepare(
        'SELECT role, content, reasoning_content, created_at FROM qna_logs
         WHERE user_id = :uid AND keyword = :kw AND chain_signature = :sig
         ORDER BY id ASC'
    );
    $stmt->execute([
        'uid' => $userId,
        'kw'  => $conceptName,
        'sig' => $sig,
    ]);
    $qnaHistory = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 4. 拼接 Markdown
    $markdown = buildMarkdown(
        $conceptName,
        $fullChain,
        $baseExplanation,
        $branches,
        $deepExplanation,
        $qnaHistory,
        $userId,
        $pdo
    );

    // 5. 下发附件
    $filename = buildFilename($conceptName);
    header('Content-Type: text/markdown; charset=utf-8');
    // RFC 5987 保证中文文件名兼容
    header(
        'Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"; ' .
        "filename*=UTF-8''" . rawurlencode($filename)
    );
    header('Content-Length: ' . strlen($markdown));
    header('Cache-Control: no-store');
    echo $markdown;
    exit;

} catch (Exception $exception) {
    AppLogger::error('EXPORT_CONCEPT_FAILED', [
        'message' => $exception->getMessage(),
        'trace'   => $exception->getTraceAsString(),
    ]);
    Response::error('SERVER_ERROR', '导出失败，请稍后重试', 500, AppConfig::isDebug() ? $exception->getMessage() : null);
}

// -------------------------------------------------------------
// 辅助函数
// -------------------------------------------------------------

/**
 * 构造完整 Markdown 文档
 */
function buildMarkdown(
    string $keyword,
    array  $fullChain,
    string $baseExplanation,
    array  $branches,
    string $deepExplanation,
    array  $qnaHistory,
    int    $userId,
    PDO    $pdo
): string {
    $now = app_now(); // 'YYYY-MM-DD HH:MM:SS'

    // 查询用户名（如查询失败则用 id 兜底）
    $username = (string) $userId;
    try {
        $userStmt = $pdo->prepare('SELECT username FROM users WHERE id = :id');
        $userStmt->execute(['id' => $userId]);
        $row = $userStmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['username'])) {
            $username = (string) $row['username'];
        }
    } catch (Throwable $_) {
        // 查询失败忽略
    }

    $chainText = implode(' > ', $fullChain);
    $chainBreadcrumb = '';
    if (count($fullChain) > 1) {
        $items = [];
        foreach ($fullChain as $i => $k) {
            if ($i === count($fullChain) - 1) {
                $items[] = '**' . escapeMdInline($k) . '**';
            } else {
                $items[] = escapeMdInline($k);
            }
        }
        $chainBreadcrumb = implode(' → ', $items);
    } else {
        $chainBreadcrumb = '**' . escapeMdInline($keyword) . '**';
    }

    $lines = [];

    // YAML front-matter
    $lines[] = '---';
    $lines[] = 'concept: ' . yamlString($keyword);
    $lines[] = 'chain: ' . yamlString($chainText);
    $lines[] = 'exported_at: ' . yamlString($now);
    $lines[] = 'exported_by: ' . yamlString($username);
    $lines[] = 'source: 思想星空';
    $lines[] = '---';
    $lines[] = '';

    // 标题
    $lines[] = '# ' . $keyword;
    $lines[] = '';
    $lines[] = '> **探索链路**：' . $chainBreadcrumb;
    $lines[] = '';

    // 基础释义
    if (trim($baseExplanation) !== '') {
        $lines[] = '## 基础释义';
        $lines[] = '';
        $lines[] = rtrim($baseExplanation);
        $lines[] = '';
    }

    // 分支推演
    if (!empty($branches)) {
        $lines[] = '## 分支推演方向';
        $lines[] = '';
        foreach ($branches as $b) {
            if (!is_array($b)) continue;
            $next = $b['next_keyword'] ?? ($b['keyword'] ?? '');
            $dir  = $b['direction_name'] ?? ($b['label'] ?? '');
            $reason = $b['reason'] ?? '';
            if ($next === '') continue;
            $line = '- **' . escapeMdInline((string) $next) . '**';
            if ($dir !== '')    $line .= '（' . escapeMdInline((string) $dir) . '）';
            if ($reason !== '') $line .= '：' . escapeMdInline((string) $reason);
            $lines[] = $line;
        }
        $lines[] = '';
    }

    // 深度解析
    $lines[] = '---';
    $lines[] = '';
    $lines[] = '## 深度解析';
    $lines[] = '';
    if (trim($deepExplanation) !== '') {
        $lines[] = rtrim($deepExplanation);
    } else {
        $lines[] = '> *尚未生成深度解析。可在对应链路下点击"深度解析"触发 AI 生成。*';
    }
    $lines[] = '';

    // 追问对话
    if (!empty($qnaHistory)) {
        $roundCount = 0;
        foreach ($qnaHistory as $entry) {
            if (($entry['role'] ?? '') === 'user') $roundCount++;
        }

        $lines[] = '---';
        $lines[] = '';
        $lines[] = '## 追问对话（共 ' . $roundCount . ' 轮）';
        $lines[] = '';

        foreach ($qnaHistory as $entry) {
            $role      = (string) ($entry['role'] ?? '');
            $content   = (string) ($entry['content'] ?? '');
            $reasoning = (string) ($entry['reasoning_content'] ?? '');
            $ts        = (string) ($entry['created_at'] ?? '');

            if ($role === 'user') {
                $lines[] = '### 💬 我' . ($ts !== '' ? '  <sub>' . escapeMdInline($ts) . '</sub>' : '');
            } elseif ($role === 'assistant' || $role === 'ai') {
                $lines[] = '### 🤖 AI' . ($ts !== '' ? '  <sub>' . escapeMdInline($ts) . '</sub>' : '');
            } else {
                // 未知 role，原样标注
                $lines[] = '### ' . escapeMdInline($role);
            }
            $lines[] = '';
            // 思考过程使用 <details> 折叠，不展开默认不干扰阅读
            if (trim($reasoning) !== '') {
                $lines[] = '<details>';
                $lines[] = '<summary>💡 思考过程（点击展开）</summary>';
                $lines[] = '';
                $lines[] = rtrim($reasoning);
                $lines[] = '';
                $lines[] = '</details>';
                $lines[] = '';
            }
            $lines[] = rtrim($content);
            $lines[] = '';
        }
    }

    // 底部署名
    $lines[] = '---';
    $lines[] = '';
    $lines[] = '*由思想星空（Marx-Nexus）导出 · ' . $now . '*';
    $lines[] = '';

    return implode("\n", $lines);
}

/**
 * 生成文件名：<keyword>_YYYYMMDD-HHMMSS.md
 * 中文保留，Windows/macOS 通用非法字符替换为下划线。
 */
function buildFilename(string $keyword): string {
    $safe = preg_replace('/[\\/:*?"<>|\r\n\t]/u', '_', $keyword);
    if ($safe === null || $safe === '') $safe = 'concept';
    $ts = date('Ymd-His');
    return $safe . '_' . $ts . '.md';
}

/**
 * YAML 字符串值转义：含特殊字符时加引号并转义。
 */
function yamlString(string $s): string {
    if ($s === '') return '""';
    // 简单规则：含冒号/引号/#/换行/首尾空白时用双引号包裹
    if (preg_match('/[:#\r\n"\\\\]|^\s|\s$/', $s)) {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }
    return $s;
}

/**
 * 简易 Markdown 内联转义：避免 keyword/reason/时间戳里含 '*_`' 等破坏布局。
 * 保持最小侵入——只转义最可能破坏结构的字符。
 */
function escapeMdInline(string $s): string {
    return str_replace(
        ['\\', '`', '*', '_', '[', ']', '<', '>'],
        ['\\\\', '\\`', '\\*', '\\_', '\\[', '\\]', '\\<', '\\>'],
        $s
    );
}

// =============================================================
// 学习路径模式
// =============================================================

/**
 * 学习路径模式入口：根据 path_id+item_id 拉数据 → 拼 Markdown → 下发附件。
 */
function handleLearningExport(PDO $pdo, int $userId, int $pathId, int $itemId): void {
    $repo = new LearningConceptRepository($pdo);

    // 1. 路径 + 当前步骤上下文（鉴权也在 getContext 里：仅返回属于本用户的路径）
    $context = $repo->getContext($pathId, $itemId, $userId);
    if ($context === null) {
        Response::error('NOT_FOUND', '学习路径步骤不存在或无权限访问', 404);
        return;
    }

    // 2. 概念主体（base / deep）
    $concept = $repo->findByItem($pathId, $itemId, $userId);
    if ($concept === null) {
        Response::error('CONCEPT_NOT_FOUND', '尚未生成基础释义，请先在学习路径中打开此步骤', 404);
        return;
    }

    // 3. 追问历史
    $qnaHistory = $repo->getQnaHistory((int) $concept['id'], $userId);

    // 4. 构建 Markdown
    $markdown = buildLearningMarkdown($context, $concept, $qnaHistory, $userId, $pdo);

    // 5. 下发附件
    $filename = buildLearningFilename($context);
    header('Content-Type: text/markdown; charset=utf-8');
    header(
        'Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"; ' .
        "filename*=UTF-8''" . rawurlencode($filename)
    );
    header('Content-Length: ' . strlen($markdown));
    header('Cache-Control: no-store');
    echo $markdown;
}

/**
 * 拼接学习路径模式的完整 Markdown 文档。
 *
 * 结构：YAML front-matter（含 path_id/item_id/path_title/step_index）
 *  → # 标题（keyword）
 *  → > 引用块：路径标题 · 第 N 步 · 选中理由
 *  → ## 基础释义
 *  → ## 下一步学习方向（若有）
 *  → ## 深度解析
 *  → ## 追问对话
 *  → 底部署名
 */
function buildLearningMarkdown(
    array $context,
    array $concept,
    array $qnaHistory,
    int   $userId,
    PDO   $pdo
): string {
    $now = app_now();

    // 用户名（兜底用 id）
    $username = (string) $userId;
    try {
        $stmt = $pdo->prepare('SELECT username FROM users WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['username'])) {
            $username = (string) $row['username'];
        }
    } catch (Throwable $_) {
    }

    $keyword     = (string) $concept['keyword'];
    $base        = (string) ($concept['base_explanation'] ?? '');
    $deep        = (string) ($concept['deep_explanation'] ?? '');
    $pathTitle   = (string) ($context['path']['title'] ?? '');
    $pathGoal    = (string) ($context['path']['goal'] ?? '');
    $stepReason  = (string) ($context['item']['reason'] ?? '');
    $orderIndex  = (int)    ($context['item']['order_index'] ?? 0);
    // order_index 可能从 0 起，展示时 +1 转为人类视角
    $stepNumber  = $orderIndex + 1;
    $totalSteps  = is_array($context['items'] ?? null) ? count($context['items']) : 0;
    $next        = $context['next'] ?? null;
    $previous    = $context['previous'] ?? null;

    $lines = [];

    // YAML front-matter
    $lines[] = '---';
    $lines[] = 'concept: ' . yamlString($keyword);
    $lines[] = 'scope: learning_path';
    $lines[] = 'path_id: ' . (int) ($context['path']['id'] ?? 0);
    $lines[] = 'item_id: ' . (int) ($context['item']['id'] ?? 0);
    if ($pathTitle !== '') {
        $lines[] = 'path_title: ' . yamlString($pathTitle);
    }
    if ($pathGoal !== '') {
        $lines[] = 'path_goal: ' . yamlString($pathGoal);
    }
    $lines[] = 'step_index: ' . $stepNumber;
    if ($totalSteps > 0) {
        $lines[] = 'step_total: ' . $totalSteps;
    }
    $lines[] = 'exported_at: ' . yamlString($now);
    $lines[] = 'exported_by: ' . yamlString($username);
    $lines[] = 'source: 思想星空';
    $lines[] = '---';
    $lines[] = '';

    // 标题
    $lines[] = '# ' . $keyword;
    $lines[] = '';

    // 引用块：路径定位
    $loc = [];
    if ($pathTitle !== '') {
        $loc[] = '**学习路径**：' . escapeMdInline($pathTitle);
    }
    if ($totalSteps > 0) {
        $loc[] = '**第 ' . $stepNumber . ' 步 / 共 ' . $totalSteps . ' 步**';
    } elseif ($stepNumber > 0) {
        $loc[] = '**第 ' . $stepNumber . ' 步**';
    }
    if ($stepReason !== '') {
        $loc[] = '**选中理由**：' . escapeMdInline($stepReason);
    }
    if (!empty($loc)) {
        $lines[] = '> ' . implode(' · ', $loc);
        $lines[] = '';
    }

    // 基础释义
    if (trim($base) !== '') {
        $lines[] = '## 基础释义';
        $lines[] = '';
        $lines[] = rtrim($base);
        $lines[] = '';
    }

    // 路径上下文：上一步 / 下一步
    if ($previous || $next) {
        $lines[] = '## 路径中的位置';
        $lines[] = '';
        if ($previous) {
            $lines[] = '- **上一步**：' . escapeMdInline((string) ($previous['keyword'] ?? ''));
        }
        if ($next) {
            $reason = (string) ($next['reason'] ?? '');
            $line = '- **下一步**：' . escapeMdInline((string) ($next['keyword'] ?? ''));
            if ($reason !== '') $line .= '（' . escapeMdInline($reason) . '）';
            $lines[] = $line;
        }
        $lines[] = '';
    }

    // 深度解析
    $lines[] = '---';
    $lines[] = '';
    $lines[] = '## 深度解析';
    $lines[] = '';
    if (trim($deep) !== '') {
        $lines[] = rtrim($deep);
    } else {
        $lines[] = '> *尚未生成深度解析。可在学习路径页面打开此步骤并点击"深度解析"触发 AI 生成。*';
    }
    $lines[] = '';

    // 追问对话
    if (!empty($qnaHistory)) {
        $roundCount = 0;
        foreach ($qnaHistory as $entry) {
            if (($entry['role'] ?? '') === 'user') $roundCount++;
        }

        $lines[] = '---';
        $lines[] = '';
        $lines[] = '## 追问对话（共 ' . $roundCount . ' 轮）';
        $lines[] = '';

        foreach ($qnaHistory as $entry) {
            $role      = (string) ($entry['role'] ?? '');
            $content   = (string) ($entry['content'] ?? '');
            $reasoning = (string) ($entry['reasoning_content'] ?? '');
            $ts        = (string) ($entry['created_at'] ?? '');

            if ($role === 'user') {
                $lines[] = '### 💬 我' . ($ts !== '' ? '  <sub>' . escapeMdInline($ts) . '</sub>' : '');
            } elseif ($role === 'assistant' || $role === 'ai') {
                $lines[] = '### 🤖 AI' . ($ts !== '' ? '  <sub>' . escapeMdInline($ts) . '</sub>' : '');
            } else {
                $lines[] = '### ' . escapeMdInline($role);
            }
            $lines[] = '';
            if (trim($reasoning) !== '') {
                $lines[] = '<details>';
                $lines[] = '<summary>💡 思考过程（点击展开）</summary>';
                $lines[] = '';
                $lines[] = rtrim($reasoning);
                $lines[] = '';
                $lines[] = '</details>';
                $lines[] = '';
            }
            $lines[] = rtrim($content);
            $lines[] = '';
        }
    }

    // 底部署名
    $lines[] = '---';
    $lines[] = '';
    $lines[] = '*由思想星空（Marx-Nexus）导出 · ' . $now . '*';
    $lines[] = '';

    return implode("\n", $lines);
}

/**
 * 学习路径模式文件名：<路径标题>_第N步_<keyword>_YYYYMMDD-HHMMSS.md
 * Windows/macOS 通用非法字符替换为下划线。
 */
function buildLearningFilename(array $context): string {
    $title = (string) ($context['path']['title'] ?? '');
    $kw    = (string) ($context['item']['keyword'] ?? 'concept');
    $idx   = (int) ($context['item']['order_index'] ?? 0) + 1;

    $parts = [];
    if ($title !== '') $parts[] = $title;
    $parts[] = '第' . $idx . '步';
    $parts[] = $kw;

    $name = implode('_', $parts);
    $safe = preg_replace('/[\\/:*?"<>|\r\n\t]/u', '_', $name);
    if ($safe === null || $safe === '') $safe = 'learning_concept';

    $ts = date('Ymd-His');
    return $safe . '_' . $ts . '.md';
}
