<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET', 'POST', 'PATCH', 'DELETE']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$pdo = ChatDatabase::getInstance()->getPDO();
$categoryRepo = new ChatArchiveCategoryRepository($pdo);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        Response::success([
            'categories' => $categoryRepo->listByUser($userId),
            'default_category' => ['id' => 0, 'name' => '未分类'],
        ]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
        if ($id <= 0) {
            Response::error('VALIDATION_FAILED', '分类 ID 无效', 400);
            exit;
        }
        $category = $categoryRepo->findForUser($id, $userId);
        if ($category === null) {
            Response::error('NOT_FOUND', '分类不存在或无权访问', 404);
            exit;
        }
        $categoryRepo->deleteIfEmpty($id, $userId);
        Response::success(['deleted' => true], '分类已删除');
        exit;
    }

    $body = chatReadJsonBody();
    $name = isset($body['name']) ? trim((string)$body['name']) : '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $category = $categoryRepo->create($userId, $name);
        Response::success(['category' => $category], '分类已创建', [], 201);
        exit;
    }

    if ($id <= 0) {
        Response::error('VALIDATION_FAILED', '分类 ID 无效', 400);
        exit;
    }
    $category = $categoryRepo->findForUser($id, $userId);
    if ($category === null) {
        Response::error('NOT_FOUND', '分类不存在或无权访问', 404);
        exit;
    }
    $updated = $categoryRepo->update($id, $userId, $name);
    Response::success(['category' => $updated], '分类已更新');
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (RuntimeException $e) {
    Response::error('CATEGORY_NOT_EMPTY', $e->getMessage(), 409);
} catch (Throwable $e) {
    AppLogger::error('CHAT_ARCHIVE_CATEGORIES_FAILED', ['message' => $e->getMessage(), 'category_id' => $id, 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '归档分类操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
