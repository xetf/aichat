<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET']);
$user = chatRequireUser();
$userId = (int)$user['id'];

$query = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$query = preg_replace('/\s+/u', ' ', $query) ?? $query;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = isset($_GET['limit']) ? max(1, min(50, (int)$_GET['limit'])) : 20;
$includeArchived = !isset($_GET['include_archived']) || $_GET['include_archived'] !== '0';

if ($query === '') {
    Response::success([
        'results' => [],
        'pagination' => [
            'page' => $page,
            'per_page' => $limit,
            'has_more' => false,
        ],
        'query' => '',
        'terms' => [],
    ]);
    exit;
}

$queryLength = function_exists('mb_strlen') ? mb_strlen($query, 'UTF-8') : strlen($query);
if ($queryLength > 120) {
    Response::error('VALIDATION_FAILED', 'Search text must be 120 characters or fewer', 400);
    exit;
}

try {
    $pdo = ChatDatabase::getInstance()->getPDO();
    $messageRepo = new ChatMessageRepository($pdo);
    $data = $messageRepo->searchByUser($userId, $query, $limit, $page, $includeArchived);

    Response::success([
        'results' => $data['results'],
        'pagination' => [
            'page' => $data['page'],
            'per_page' => $data['per_page'],
            'has_more' => $data['has_more'],
        ],
        'query' => $data['query'],
        'terms' => $data['terms'],
    ]);
} catch (Throwable $e) {
    AppLogger::error('CHAT_SEARCH_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
    Response::error('SERVER_ERROR', 'Search failed. Please try again later.', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
