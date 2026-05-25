<?php
/**
 * @file public/chat/api/admin/deploy.php
 * @brief Admin API：一键部署（deploy/1panel-deploy.sh + Office 检测 + 重启）
 *
 * 仅 super_admin 可访问。
 *
 * GET                                      → 环境探测
 * POST body { action: "run_all", ... }     → 执行完整 SOP
 */

require_once __DIR__ . '/../bootstrap.php';
require_once API_DIR . '/classes/Permission.php';
require_once dirname(__DIR__, 2) . '/classes/ChatDeployRunner.php';

chatRequireMethod(['GET', 'POST']);
Permission::requireSuperAdmin();

// 部署 + smoke 可能 30s+，避免 fastcgi 超时
@set_time_limit(300);
@ini_set('max_execution_time', '300');

$runner = new ChatDeployRunner();

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        Response::success($runner->status());
        exit;
    }

    $body = chatReadJsonBody();
    $action = trim((string)($body['action'] ?? ''));

    switch ($action) {
        case 'run_all':
            $result = $runner->runAll(
                (string)($body['php_container'] ?? 'xzmustudy'),
                (string)($body['project_path_in_container'] ?? '/www/sites/test/index'),
                (string)($body['composer_mirror'] ?? 'https://mirrors.aliyun.com/composer/')
            );
            Response::success($result, $result['success'] ? '部署完成' : '部分步骤失败，请查看输出');
            break;

        default:
            Response::error('INVALID_ACTION', '未知操作：' . $action, 400);
            break;
    }
} catch (Throwable $e) {
    AppLogger::error('CHAT_DEPLOY_FAILED', ['message' => $e->getMessage()]);
    Response::error('CHAT_DEPLOY_FAILED', $e->getMessage(), 500);
}
