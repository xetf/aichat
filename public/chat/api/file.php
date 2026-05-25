<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$preview = !empty($_GET['preview']);

if ($id <= 0) {
    Response::error('VALIDATION_FAILED', '缺少文件 ID', 400);
    exit;
}

try {
    $pdo = ChatDatabase::getInstance()->getPDO();
    $repo = new ChatGeneratedFileRepository($pdo);
    $storage = new ChatGeneratedFileStorageService($repo);
    $file = $storage->findForUser($id, $userId);
    if ($file === null) {
        Response::error('NOT_FOUND', '文件不存在或无权访问', 404);
        exit;
    }
    $path = $storage->absolutePath($file);
    if (!is_file($path) || !is_readable($path)) {
        Response::error('NOT_FOUND', '文件不存在', 404);
        exit;
    }
    if (function_exists('session_write_close')) {
        session_write_close();
    }
    $name = (string)($file['file_name'] ?? ('file-' . $id));
    $mime = (string)($file['mime_type'] ?? 'application/octet-stream');
    $disposition = ($preview && stripos($mime, 'text/html') === 0) ? 'inline' : 'attachment';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    if ($disposition === 'inline') {
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data: https: http:; font-src data:; sandbox");
    }
    header("Content-Disposition: {$disposition}; filename=\"" . addcslashes($name, "\\\"") . "\"; filename*=UTF-8''" . rawurlencode($name));
    readfile($path);
} catch (Throwable $e) {
    AppLogger::error('CHAT_GENERATED_FILE_READ_FAILED', ['message' => $e->getMessage(), 'file_id' => $id, 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '读取文件失败', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
