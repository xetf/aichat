<?php

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET']);
$user = chatRequireUser();
$userId = (int)$user['id'];

try {
    $pdo = ChatDatabase::getInstance()->getPDO();
    $settingsRepo = new ChatSettingsRepository($pdo);

    $providers = $settingsRepo->getModelOptions(true, $userId);
    $defaultId = 0;
    foreach ($providers as $p) {
        if (!empty($p['is_default'])) {
            $defaultId = (int)$p['id'];
            break;
        }
    }
    if ($defaultId === 0 && !empty($providers)) {
        $defaultId = (int)$providers[0]['id'];
    }

    $settings = $settingsRepo->getAll(true);
    $imageToolInputEnabled = !empty($settings['chat.agent_enabled'])
        && !empty($settings['chat.tools_enabled'])
        && $settingsRepo->imageToolInputEnabledForUser($userId);

    Response::success([
        'capabilities' => [
            'providers' => $providers,
            'default_provider_id' => $defaultId,
            'image_tool' => [
                'input_enabled' => $imageToolInputEnabled,
            ],
        ],
    ]);
} catch (Throwable $e) {
    AppLogger::error('CHAT_PROVIDER_CAPS_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '获取模型能力失败', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
