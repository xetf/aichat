<?php

require_once __DIR__ . '/../bootstrap.php';
require_once API_DIR . '/classes/Permission.php';

chatRequireMethod(['GET', 'POST']);
Permission::requireSuperAdmin();

try {
    $chatPdo = ChatDatabase::getInstance()->getPDO();
    $mainPdo = Database::getInstance()->getPDO();
    $inspector = new ChatContextInspector($chatPdo);
    $method = $_SERVER['REQUEST_METHOD'];
    $body = $method === 'POST' ? chatReadJsonBody() : [];
    $action = $method === 'GET'
        ? trim((string)($_GET['action'] ?? 'users'))
        : trim((string)($body['action'] ?? 'preview'));

    if ($method === 'GET') {
        if ($action === 'overview') {
            Response::success(['overview' => $inspector->overview()]);
            exit;
        }
        if ($action === 'users') {
            Response::success(['users' => $inspector->listUsers($mainPdo)]);
            exit;
        }
        if ($action === 'conversations') {
            $userId = max(0, (int)($_GET['user_id'] ?? 0));
            if ($userId <= 0) {
                Response::error('VALIDATION_FAILED', '需要选择用户', 400);
                exit;
            }
            Response::success(['conversations' => $inspector->listConversations($userId)]);
            exit;
        }
        if ($action === 'messages') {
            $userId = max(0, (int)($_GET['user_id'] ?? 0));
            $conversationId = max(0, (int)($_GET['conversation_id'] ?? 0));
            if ($userId <= 0 || $conversationId <= 0) {
                Response::error('VALIDATION_FAILED', '需要选择用户和会话', 400);
                exit;
            }
            Response::success(['messages' => $inspector->listAssistantMessages($conversationId, $userId)]);
            exit;
        }
        if ($action === 'errors') {
            $limit = max(1, min(100, (int)($_GET['limit'] ?? 20)));
            Response::success(['errors' => $inspector->listRecentErrors($limit)]);
            exit;
        }
        if ($action === 'stuck') {
            $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
            $staleSeconds = max(60, min(86400, (int)($_GET['stale_seconds'] ?? 300)));
            Response::success(['stuck' => $inspector->listStuckGenerationArtifacts($limit, $staleSeconds)]);
            exit;
        }
        if ($action === 'agent_activity') {
            $limit = max(1, min(100, (int)($_GET['limit'] ?? 30)));
            Response::success(['agent_activity' => $inspector->listRecentAgentActivity($limit)]);
            exit;
        }
        Response::error('INVALID_ACTION', '未知操作', 400);
        exit;
    }

    if ($action === 'repair_stuck') {
        $staleSeconds = max(60, min(86400, (int)($body['stale_seconds'] ?? 300)));
        Response::success(['repair' => $inspector->repairStuckGenerationArtifacts($staleSeconds)]);
        exit;
    }

    if ($action !== 'preview') {
        Response::error('INVALID_ACTION', '未知操作', 400);
        exit;
    }
    $userId = max(0, (int)($body['user_id'] ?? 0));
    $conversationId = max(0, (int)($body['conversation_id'] ?? 0));
    $assistantMessageId = max(0, (int)($body['assistant_message_id'] ?? 0));
    if ($userId <= 0 || $conversationId <= 0 || $assistantMessageId <= 0) {
        Response::error('VALIDATION_FAILED', '需要选择用户、会话和助手消息', 400);
        exit;
    }
    $preview = $inspector->preview($conversationId, $userId, $assistantMessageId, [
        'request_now' => trim((string)($body['request_now'] ?? '')),
        'mode' => trim((string)($body['mode'] ?? 'historical')),
        'provider_id' => isset($body['provider_id']) ? (int)$body['provider_id'] : 0,
    ]);
    Response::success(['preview' => $preview]);
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_CONTEXT_DEBUG_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '上下文调试失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
