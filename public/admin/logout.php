<?php
/**
 * @file admin/logout.php
 * @brief 后台退出 — 销毁 Session 并重定向到登录页
 */

require_once __DIR__ . '/../api/bootstrap.php';
require_once __DIR__ . '/../api/classes/SessionManager.php';

SessionManager::start();
SessionManager::logout();

header('Location: /admin/login.php');
exit;
