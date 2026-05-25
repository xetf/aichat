<?php
/**
 * @file heartbeat.php
 * @brief 在线心跳 — 前端定时调用，后端仅更新 last_heartbeat_at
 * @method POST
 */

require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/classes/SessionManager.php';
require_once __DIR__ . '/classes/Database.php';

SessionManager::start();
$userId = SessionManager::getUserId();

if ($userId === null) {
    Response::error('AUTH_REQUIRED', '请先登录', 401);
    exit;
}

$pdo = Database::getInstance()->getPDO();
$pdo->prepare("UPDATE users SET last_heartbeat_at = :now WHERE id = :id")
    ->execute([':id' => $userId, ':now' => app_now()]);

Response::success(null, 'ok');
