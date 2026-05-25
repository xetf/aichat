<?php
/**
 * @file prompts.php
 * @brief Admin API：AI 提示词管理（列表、保存、恢复默认）
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/PromptService.php';
require_once __DIR__ . '/../classes/SessionManager.php';

Permission::requireSuperAdmin();

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = $_GET['action'] ?? '';

    if ($method === 'GET') {
        Response::success(['prompts' => PromptService::listPrompts()]);
    }

    if (in_array($method, ['POST', 'PUT'], true)) {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            Response::error('INVALID_REQUEST', '请求体必须是有效 JSON', 400);
        }

        if ($action === 'restore') {
            $key = trim($input['key'] ?? '');
            PromptService::restore($key);
            AppLogger::info('ADMIN_PROMPT_RESTORED', [
                'operator' => SessionManager::getUserId(),
                'key' => $key,
            ]);
            Response::success(['key' => $key], '已恢复默认提示词');
        }

        if ($action === 'restore-all') {
            PromptService::restoreAll();
            AppLogger::info('ADMIN_PROMPTS_RESTORED_ALL', [
                'operator' => SessionManager::getUserId(),
            ]);
            Response::success(null, '已全部恢复默认提示词');
        }

        if ($action === 'apply-default') {
            $key = trim($input['key'] ?? '');
            $definitions = PromptService::definitions();
            if (!isset($definitions[$key])) {
                Response::error('VALIDATION_FAILED', '未知的提示词键', 400);
            }
            $defaultContent = $definitions[$key]['default_content'];
            PromptService::save($key, $defaultContent, SessionManager::getUserId());
            AppLogger::info('ADMIN_PROMPT_APPLIED_DEFAULT', [
                'operator' => SessionManager::getUserId(),
                'key' => $key,
            ]);
            Response::success(['key' => $key], '已将代码默认值写入，可在此基础上继续编辑');
        }

        if ($action === 'save-template') {
            $key = trim($input['key'] ?? '');
            $name = trim($input['name'] ?? '');
            $content = (string)($input['content'] ?? '');
            $templateId = PromptService::saveTemplate($key, $name, $content, SessionManager::getUserId());
            AppLogger::info('ADMIN_PROMPT_TEMPLATE_SAVED', [
                'operator' => SessionManager::getUserId(),
                'key' => $key,
                'template_id' => $templateId,
            ]);
            Response::success(['key' => $key, 'template_id' => $templateId], '模板已保存');
        }

        if ($action === 'activate-template') {
            $key = trim($input['key'] ?? '');
            $templateId = (int)($input['template_id'] ?? 0);
            PromptService::activateTemplate($key, $templateId, SessionManager::getUserId());
            AppLogger::info('ADMIN_PROMPT_TEMPLATE_ACTIVATED', [
                'operator' => SessionManager::getUserId(),
                'key' => $key,
                'template_id' => $templateId,
            ]);
            Response::success(['key' => $key, 'template_id' => $templateId], '模板已启用');
        }

        if ($action === 'use-default-template') {
            $key = trim($input['key'] ?? '');
            PromptService::restore($key);
            AppLogger::info('ADMIN_PROMPT_DEFAULT_TEMPLATE_USED', [
                'operator' => SessionManager::getUserId(),
                'key' => $key,
            ]);
            Response::success(['key' => $key], '已切换为默认模板');
        }

        if ($action === 'apply-all-defaults') {
            $definitions = PromptService::definitions();
            $uid = SessionManager::getUserId();
            foreach ($definitions as $key => $def) {
                PromptService::save($key, $def['default_content'], $uid);
            }
            AppLogger::info('ADMIN_PROMPTS_APPLIED_ALL_DEFAULTS', ['operator' => $uid]);
            Response::success(null, '已将全部代码默认值写入');
        }

        $key = trim($input['key'] ?? '');
        $content = (string)($input['content'] ?? '');
        PromptService::save($key, $content, SessionManager::getUserId());

        AppLogger::info('ADMIN_PROMPT_SAVED', [
            'operator' => SessionManager::getUserId(),
            'key' => $key,
        ]);

        Response::success(['key' => $key], '提示词已保存');
    }

    Response::error('METHOD_NOT_ALLOWED', '仅支持 GET / POST / PUT', 405);
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('ADMIN_PROMPTS_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '提示词操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
