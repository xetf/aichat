<?php

require_once __DIR__ . '/../bootstrap.php';
require_once API_DIR . '/classes/Permission.php';

chatRequireMethod(['GET', 'POST']);
Permission::requireSuperAdmin();

$runner = new ChatMigrationRunner(ChatDatabase::getInstance()->getPDO());

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $status = $runner->status();
        $status['db_path'] = 'chat.sqlite';
        Response::success($status);
        exit;
    }

    $body = chatReadJsonBody();
    $action = trim((string)($body['action'] ?? ''));
    $name = trim((string)($body['name'] ?? ''));

    if ($action === 'run') {
        $executed = $runner->runAll();
        Response::success([
            'executed' => $executed,
            'count' => count($executed),
            'message' => empty($executed) ? '所有聊天迁移已是最新状态，无需执行' : '',
        ]);
        exit;
    }

    if ($action === 'run_single') {
        Response::success(['executed' => $runner->runSingle($name)]);
        exit;
    }

    if ($action === 'mark_executed') {
        Response::success(['marked' => $runner->markExecuted($name)]);
        exit;
    }

    if ($action === 'mark_all_executed') {
        $marked = $runner->markAllExecuted();
        Response::success(['marked' => $marked, 'count' => count($marked)]);
        exit;
    }

    if ($action === 'rollback') {
        Response::success(['rolled_back' => $runner->rollbackLast()]);
        exit;
    }

    Response::error('INVALID_ACTION', '未知操作', 400);
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_MIGRATE_FAILED', ['message' => $e->getMessage()]);
    Response::error('CHAT_MIGRATE_FAILED', $e->getMessage(), 500);
}
