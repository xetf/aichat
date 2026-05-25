<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    Response::error('VALIDATION_FAILED', '缺少图片 ID', 400);
    exit;
}

try {
    $pdo = ChatDatabase::getInstance()->getPDO();
    $storage = new ChatImageStorageService($pdo);
    $asset = $storage->findAssetForUser($id, $userId);
    if ($asset === null) {
        Response::error('NOT_FOUND', '图片不存在或无权访问', 404);
        exit;
    }
    $path = $storage->absolutePath($asset);
    if (!is_file($path)) {
        Response::error('NOT_FOUND', '图片文件不存在', 404);
        exit;
    }
    if (function_exists('session_write_close')) {
        session_write_close();
    }
    $mime = (string)($asset['mime'] ?? 'image/png');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
} catch (Throwable $e) {
    AppLogger::error('CHAT_IMAGE_READ_FAILED', ['message' => $e->getMessage(), 'image_id' => $id, 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '读取图片失败', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
