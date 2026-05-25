<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$conversationId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($conversationId <= 0) {
    Response::error('VALIDATION_FAILED', '会话 ID 无效', 400);
    exit;
}

$pdo = ChatDatabase::getInstance()->getPDO();
$conversationRepo = new ChatConversationRepository($pdo);
$messageRepo = new ChatMessageRepository($pdo);

try {
    $conversation = $conversationRepo->findForUser($conversationId, $userId);
    if ($conversation === null) {
        Response::error('NOT_FOUND', '会话不存在或无权访问', 404);
        exit;
    }

    $messages = $messageRepo->listByConversation($conversationId, $userId, 500);
    $title = trim((string)($conversation['title'] ?? '新对话'));
    if ($title === '') {
        $title = '新对话';
    }

    $lines = [];
    $lines[] = '# ' . $title;
    $lines[] = '';
    $lines[] = '- 导出时间：' . app_now();
    $lines[] = '- 创建时间：' . ($conversation['created_at'] ?? '');
    $lines[] = '- 更新时间：' . ($conversation['updated_at'] ?? '');
    $lines[] = '';

    $systemPrompt = trim((string)($conversation['system_prompt'] ?? ''));
    if ($systemPrompt !== '') {
        $lines[] = '## 系统指令';
        $lines[] = '';
        $lines[] = $systemPrompt;
        $lines[] = '';
    }

    $lines[] = '## 对话记录';
    $lines[] = '';

    foreach ($messages as $message) {
        $role = (string)($message['role'] ?? '');
        if ($role === 'user') {
            $label = '用户';
        } elseif ($role === 'assistant') {
            $label = 'AI';
        } else {
            $label = $role;
        }
        $lines[] = '### ' . $label . ' · ' . ($message['created_at'] ?? '');
        $lines[] = '';
        $lines[] = rtrim((string)($message['content'] ?? ''));
        $lines[] = '';

        $reasoning = trim((string)($message['reasoning_content'] ?? ''));
        if ($reasoning !== '') {
            $lines[] = '<details>';
            $lines[] = '<summary>推理内容</summary>';
            $lines[] = '';
            $lines[] = $reasoning;
            $lines[] = '';
            $lines[] = '</details>';
            $lines[] = '';
        }
    }

    $markdown = implode("\n", $lines);
    $filenameBase = preg_replace('/[^\p{L}\p{N}_-]+/u', '_', $title) ?: 'chat';
    if (function_exists('mb_substr')) {
        $filenameBase = mb_substr($filenameBase, 0, 40, 'UTF-8');
    } else {
        $filenameBase = substr($filenameBase, 0, 80);
    }
    $filename = $filenameBase . '_' . date('Ymd_His') . '.md';

    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Cache-Control: no-cache');
    echo $markdown;
} catch (Throwable $e) {
    AppLogger::error('CHAT_EXPORT_FAILED', ['message' => $e->getMessage(), 'conversation_id' => $conversationId]);
    Response::error('SERVER_ERROR', '导出失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
