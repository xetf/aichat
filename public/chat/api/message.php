<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['POST', 'DELETE']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$messageId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($messageId <= 0) {
    Response::error('VALIDATION_FAILED', '消息 ID 无效', 400);
    exit;
}

$pdo = ChatDatabase::getInstance()->getPDO();
$messageRepo = new ChatMessageRepository($pdo);
$conversationRepo = new ChatConversationRepository($pdo);

try {
    $message = $messageRepo->find($messageId, $userId);
    if ($message === null) {
        Response::error('NOT_FOUND', '消息不存在或无权访问', 404);
        exit;
    }

    $conversationId = (int)$message['conversation_id'];
    $conversation = $conversationRepo->findForUser($conversationId, $userId);
    if ($conversation === null) {
        Response::error('NOT_FOUND', '会话不存在或无权访问', 404);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        $withAssistant = !empty($_GET['with_assistant']);
        $messageRepo->softDeleteMessage($messageId, $userId, $withAssistant);
        $conversationRepo->touch($conversationId, $userId);
        Response::success([
            'deleted' => true,
            'conversation' => $conversationRepo->findForUser($conversationId, $userId),
            'messages' => $messageRepo->listByConversation($conversationId, $userId),
        ], '消息已删除');
        exit;
    }

    $body = chatReadJsonBody();
    $action = trim((string)($body['action'] ?? ''));
    if ($action !== 'switch_version') {
        Response::error('VALIDATION_FAILED', '无效的消息操作', 400);
        exit;
    }
    if (($message['role'] ?? '') !== 'user') {
        Response::error('VALIDATION_FAILED', '只有用户消息支持版本切换', 400);
        exit;
    }
    $direction = trim((string)($body['direction'] ?? 'next'));
    if (!in_array($direction, ['prev', 'next'], true)) {
        $direction = 'next';
    }
    $versionIndex = isset($body['version_index']) ? (int)$body['version_index'] : 0;
    $switched = $messageRepo->switchUserVersion($messageId, $userId, $direction, $versionIndex);
    if ($switched === null) {
        Response::error('NOT_FOUND', '目标版本不存在', 404);
        exit;
    }
    $conversationRepo->touch($conversationId, $userId);
    Response::success([
        'message' => $switched,
        'conversation' => $conversationRepo->findForUser($conversationId, $userId),
        'messages' => $messageRepo->listByConversation($conversationId, $userId),
    ], '已切换版本');
} catch (Throwable $e) {
    AppLogger::error('CHAT_MESSAGE_ACTION_FAILED', ['message' => $e->getMessage(), 'message_id' => $messageId, 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '消息操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
