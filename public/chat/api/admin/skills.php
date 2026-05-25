<?php

require_once __DIR__ . '/../bootstrap.php';
require_once API_DIR . '/classes/Permission.php';

chatRequireMethod(['GET', 'POST']);
Permission::requireSuperAdmin();

$repo = new ChatSkillRepository();

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $name = isset($_GET['name']) ? trim((string)$_GET['name']) : '';
        if ($name !== '') {
            $skill = $repo->find($name);
            if ($skill === null) {
                Response::error('NOT_FOUND', '技能不存在', 404);
                exit;
            }
            Response::success(['skill' => $skill]);
            exit;
        }
        Response::success(['skills' => $repo->listAll()]);
        exit;
    }

    $body = chatReadJsonBody();
    $action = trim((string)($body['action'] ?? 'save'));

    if ($action === 'save') {
        $skill = is_array($body['skill'] ?? null) ? $body['skill'] : [];
        $originalName = isset($body['original_name']) ? trim((string)$body['original_name']) : null;
        $saved = $repo->save($skill, $originalName);
        Response::success(['skill' => $saved], '技能已保存');
        exit;
    }

    if ($action === 'toggle') {
        $name = trim((string)($body['name'] ?? ''));
        $enabled = !empty($body['enabled']);
        $skill = $repo->setEnabled($name, $enabled);
        if ($skill === null) {
            Response::error('NOT_FOUND', '技能不存在', 404);
            exit;
        }
        Response::success(['skill' => $skill], '技能状态已更新');
        exit;
    }

    if ($action === 'delete') {
        $name = trim((string)($body['name'] ?? ''));
        $ok = $repo->delete($name);
        if (!$ok) {
            Response::error('NOT_FOUND', '技能不存在或删除失败', 404);
            exit;
        }
        Response::success(['deleted' => true], '技能已删除');
        exit;
    }

    Response::error('INVALID_ACTION', '未知操作', 400);
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_ADMIN_SKILLS_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '技能操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
