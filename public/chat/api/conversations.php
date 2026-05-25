<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET', 'POST']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$pdo = ChatDatabase::getInstance()->getPDO();
$conversationRepo = new ChatConversationRepository($pdo);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $archived = isset($_GET['archived']) && $_GET['archived'] === '1';
        $categoryId = isset($_GET['category_id']) ? (int)$_GET['category_id'] : null;

        if ($archived) {
            // 归档会话列表
            $conversations = $conversationRepo->listArchivedByUser($userId, $categoryId);
        } else {
            // 主列表（仅非归档）
            $conversations = $conversationRepo->listByUser($userId);
        }

        Response::success([
            'conversations' => $conversations,
        ]);
        exit;
    }

    $body = chatReadJsonBody();
    $title = isset($body['title']) ? trim((string)$body['title']) : '新对话';
    $systemPrompt = isset($body['system_prompt']) ? trim((string)$body['system_prompt']) : '';
    $conversation = $conversationRepo->create($userId, $title !== '' ? $title : '新对话', $systemPrompt);

    Response::success([
        'conversation' => $conversation,
    ], '会话创建成功', [], 201);
} catch (Throwable $e) {
    AppLogger::error('CHAT_CONVERSATIONS_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '会话操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
