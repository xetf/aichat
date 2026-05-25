<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET', 'POST', 'PATCH', 'DELETE']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$pdo = ChatDatabase::getInstance()->getPDO();
$promptRepo = new ChatGlobalPromptRepository($pdo);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $stats = $promptRepo->countGroupedByUser($userId);
        Response::success([
            'prompts' => $promptRepo->listByUser($userId),
            'total' => (int)($stats['total'] ?? 0),
            'enabled_count' => (int)($stats['enabled'] ?? 0),
        ]);
        exit;
    }

    $body = chatReadJsonBody();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $created = $promptRepo->create(
            $userId,
            (string)($body['title'] ?? ''),
            (string)($body['content'] ?? ''),
            array_key_exists('enabled', $body) ? !empty($body['enabled']) : true
        );
        Response::success(['prompt' => $created], '全局提示词已保存', [], 201);
        exit;
    }

    $promptId = isset($_GET['id']) ? (int)$_GET['id'] : (int)($body['id'] ?? 0);
    if ($promptId <= 0) {
        Response::error('VALIDATION_FAILED', '全局提示词 ID 无效', 400);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        if (!$promptRepo->softDelete($promptId, $userId)) {
            Response::error('NOT_FOUND', '全局提示词不存在或无权访问', 404);
            exit;
        }
        Response::success(['deleted' => true], '全局提示词已删除');
        exit;
    }

    $fields = [];
    if (array_key_exists('title', $body)) {
        $fields['title'] = (string)$body['title'];
    }
    if (array_key_exists('content', $body)) {
        $fields['content'] = (string)$body['content'];
    }
    if (array_key_exists('enabled', $body)) {
        $fields['enabled'] = !empty($body['enabled']);
    }
    if (array_key_exists('sort_order', $body)) {
        $fields['sort_order'] = (int)$body['sort_order'];
    }

    $updated = $promptRepo->update($promptId, $userId, $fields);
    if ($updated === null) {
        Response::error('NOT_FOUND', '全局提示词不存在或无权访问', 404);
        exit;
    }
    Response::success(['prompt' => $updated], '全局提示词已更新');
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_GLOBAL_PROMPT_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '全局提示词操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
