<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['POST']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$body = chatReadJsonBody();
$runId = trim((string)($body['run_id'] ?? ''));

if ($runId === '') {
    Response::error('VALIDATION_FAILED', '缺少生成任务 ID', 400);
    exit;
}

try {
    $pdo = ChatDatabase::getInstance()->getPDO();
    $runRepo = new ChatGenerationRunRepository($pdo);
    $run = $runRepo->requestStop($runId, $userId);
    if ($run === null) {
        Response::error('NOT_FOUND', '生成任务不存在或无权访问', 404);
        exit;
    }
    Response::success(['run' => $run], '已请求停止生成');
} catch (Throwable $e) {
    AppLogger::error('CHAT_STOP_FAILED', ['message' => $e->getMessage(), 'run_id' => $runId, 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '停止生成失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
