<?php

/**
 * /chat/api/public_status.php — 聊天模块对外可见性
 *
 * 公开接口（不要求登录），供主站个人中心 / 移动端入口判断是否渲染「BT」入口。
 * 仅返回布尔开关，不暴露 provider / 模型 / 设置详情。
 *
 * 响应：
 *   { success: true, data: {
 *       enabled: bool,           // chat.enabled：聊天功能总开关
 *       entry_visible: bool,     // chat.entry_visible：是否在主站个人中心显示入口
 *       login_required: bool     // 当前会话是否需要登录（true=未登录）
 *   } }
 */

require_once __DIR__ . '/bootstrap.php';

chatRequireMethod(['GET']);

try {
    $pdo = ChatDatabase::getInstance()->getPDO();
    $settingsRepo = new ChatSettingsRepository($pdo);
    $settings = $settingsRepo->getAll();

    $enabled = !empty($settings['chat.enabled']);
    // 默认开（未配置时返回 true，避免老库部署时 BT 入口意外消失）
    $entryVisible = !array_key_exists('chat.entry_visible', $settings)
        ? true
        : !empty($settings['chat.entry_visible']);

    SessionManager::start();
    $loginRequired = SessionManager::getUserId() === null;

    Response::success([
        'enabled' => $enabled,
        'entry_visible' => $entryVisible,
        'login_required' => $loginRequired,
    ]);
} catch (Throwable $e) {
    AppLogger::warning('CHAT_PUBLIC_STATUS_FAILED', ['message' => $e->getMessage()]);
    // 任何异常都给安全默认值：入口不显示，避免错误页面
    Response::success([
        'enabled' => false,
        'entry_visible' => false,
        'login_required' => true,
    ]);
}
