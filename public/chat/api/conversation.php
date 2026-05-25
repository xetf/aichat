<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET', 'PATCH', 'DELETE']);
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
$runRepo = new ChatGenerationRunRepository($pdo);

try {
    $conversation = $conversationRepo->findForUser($conversationId, $userId);
    if ($conversation === null) {
        Response::error('NOT_FOUND', '会话不存在或无权访问', 404);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $limit = isset($_GET['limit']) ? max(1, min(500, (int)$_GET['limit'])) : 50;
        $beforeId = isset($_GET['before_id']) ? max(1, (int)$_GET['before_id']) : 0;
        $afterId = isset($_GET['after_id']) ? max(1, (int)$_GET['after_id']) : 0;
        $anchorId = isset($_GET['anchor_message_id']) ? max(1, (int)$_GET['anchor_message_id']) : 0;
        $hasMore = false;
        $hasMoreAfter = false;
        $anchorMessageId = 0;

        if ($anchorId > 0) {
            $beforeLimit = isset($_GET['before']) ? max(0, min(200, (int)$_GET['before'])) : 25;
            $afterLimit = isset($_GET['after']) ? max(0, min(200, (int)$_GET['after'])) : 25;
            $window = $messageRepo->listAroundMessage($conversationId, $userId, $anchorId, $beforeLimit, $afterLimit);
            if ($window === null) {
                Response::error('NOT_FOUND', 'Message not found or inaccessible', 404);
                exit;
            }
            $messages = $window['messages'];
            $hasMore = !empty($window['has_more_before']);
            $hasMoreAfter = !empty($window['has_more_after']);
            $anchorMessageId = (int)$window['anchor_message_id'];
        } elseif ($afterId > 0) {
            $window = $messageRepo->listAfterMessage($conversationId, $userId, $afterId, $limit);
            $messages = $window['messages'];
            $hasMoreAfter = !empty($window['has_more_after']);
        } else {
            $messages = $messageRepo->listByConversation($conversationId, $userId, $limit, $beforeId);
            $hasMore = count($messages) === $limit;
        }
        $loadedCount = count($messages);
        Response::success([
            'conversation' => $conversation,
            'messages' => $messages,
            'active_run' => $runRepo->findActiveForConversation($conversationId, $userId),
            'pagination' => [
                'has_more' => $hasMore,
                'has_more_before' => $hasMore,
                'has_more_after' => $hasMoreAfter,
                'loaded_count' => $loadedCount,
                'anchor_message_id' => $anchorMessageId,
            ],
        ]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        $conversationRepo->softDelete($conversationId, $userId);
        Response::success(['deleted' => true], '会话已删除');
        exit;
    }

    $body = chatReadJsonBody();
    $allowedBody = [];
    if (array_key_exists('title', $body)) {
        $title = trim((string)$body['title']);
        if ($title === '') {
            Response::error('VALIDATION_FAILED', '标题不能为空', 400);
            exit;
        }
        if ((function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title)) > 80) {
            Response::error('VALIDATION_FAILED', '标题不能超过 80 个字符', 400);
            exit;
        }
        $allowedBody['title'] = $title;
    }
    if (array_key_exists('system_prompt', $body)) {
        $systemPrompt = trim((string)$body['system_prompt']);
        if ((function_exists('mb_strlen') ? mb_strlen($systemPrompt, 'UTF-8') : strlen($systemPrompt)) > 4000) {
            Response::error('VALIDATION_FAILED', '系统指令不能超过 4000 个字符', 400);
            exit;
        }
        $allowedBody['system_prompt'] = $systemPrompt;
    }
    foreach (['memory_enabled', 'pinned', 'archived'] as $flag) {
        if (array_key_exists($flag, $body)) {
            $allowedBody[$flag] = !empty($body[$flag]);
        }
    }
    $updated = $conversationRepo->update($conversationId, $userId, $allowedBody);
    Response::success([
        'conversation' => $updated,
    ], '会话已更新');
} catch (Throwable $e) {
    AppLogger::error('CHAT_CONVERSATION_FAILED', ['message' => $e->getMessage(), 'conversation_id' => $conversationId]);
    Response::error('SERVER_ERROR', '会话操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
