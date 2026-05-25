<?php
/**
 * @file admin/includes/csrf.php
 * @brief 后台 CSRF 保护 — 复用 SessionManager 的 CSRF Token
 */

function csrf_token(): string
{
    return SessionManager::getCsrfToken();
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf_token" value="' . csrf_token() . '">';
}

function csrf_verify(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'GET') return;
    $token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    if (!SessionManager::validateCsrf($token)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success'=>false, 'message'=>'CSRF 验证失败，请刷新页面重试']);
        exit;
    }
}
