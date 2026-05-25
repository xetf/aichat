<?php
/**
 * @file admin/login.php
 * @brief 后台登录页 — 独立于前台，额外校验管理员角色
 */

require_once __DIR__ . '/../api/bootstrap.php';
require_once __DIR__ . '/../api/classes/SessionManager.php';
require_once __DIR__ . '/../api/classes/AuthService.php';
require_once __DIR__ . '/../api/classes/Database.php';

SessionManager::start();

// 已登录且是管理员 → 直接进入
if (SessionManager::isLoggedIn() && in_array(SessionManager::getRole(), ['content_admin','super_admin'])) {
    header('Location: /admin/index.php');
    exit;
}

$error = '';
$redirect = $_GET['redirect'] ?? '/admin/index.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF 验证
    $csrfToken = $_POST['_csrf_token'] ?? '';
    if (!SessionManager::validateCsrf($csrfToken)) {
        $error = '安全验证失败，请刷新页面后重试';
    }

    if ($error === '') {
        $identifier = trim($_POST['username_or_email'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($identifier === '' || $password === '') {
            $error = '请输入用户名/邮箱和密码';
        } else {
            $result = AuthService::authenticate($identifier, $password);
            if ($result['success']) {
                $user = $result['user'];

                if ($user['status'] === 'disabled') {
                    $error = '该账号已被禁用';
                } elseif (!in_array($user['role'], ['content_admin','super_admin'])) {
                    $error = '该账号没有后台管理权限';
                } else {
                    SessionManager::login($user['id'], $user['username'], $user['role']);
                    header('Location: ' . $redirect);
                    exit;
                }
            } else {
                $error = $result['message'] ?? '用户名/邮箱或密码错误';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>后台登录 — 思想星空</title>
    <style>
        *{margin:0;padding:0;box-sizing:border-box}
        body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;background:#f0f2f5;display:flex;justify-content:center;align-items:center;min-height:100vh;padding:16px}
        .login-box{background:#fff;border-radius:10px;padding:40px;width:100%;max-width:400px;box-shadow:0 2px 12px rgba(0,0,0,.08)}
        .login-box h1{font-size:20px;text-align:center;margin-bottom:32px;color:#1a1a2e}
        .form-group{margin-bottom:20px}
        .form-group label{display:block;font-size:13px;font-weight:500;color:#555;margin-bottom:6px}
        .form-group input{width:100%;height:44px;border:1px solid #d9d9d9;border-radius:6px;padding:0 12px;font-size:16px;transition:border-color .2s}
        .form-group input:focus{outline:none;border-color:#5b21b6;box-shadow:0 0 0 2px rgba(91,33,182,.1)}
        .btn-login{width:100%;height:46px;background:#1a1a2e;color:#fff;border:none;border-radius:6px;font-size:15px;font-weight:600;cursor:pointer;margin-top:8px}
        .btn-login:hover{background:#2d2d44}
        .error-msg{background:#fff2f0;border:1px solid #ffccc7;color:#ff4d4f;padding:10px 14px;border-radius:6px;font-size:13px;margin-bottom:20px}
        .back-link{display:block;text-align:center;margin-top:20px;font-size:13px;color:#888;text-decoration:none}
        .back-link:hover{color:#5b21b6}
        @media (max-width:480px){
            .login-box{padding:28px 22px;border-radius:12px}
            .login-box h1{font-size:18px;margin-bottom:24px}
        }
    </style>
</head>
<body>
<div class="login-box">
    <h1>管理后台登录</h1>
    <?php if ($error): ?><div class="error-msg"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
    <form method="post">
        <input type="hidden" name="_csrf_token" value="<?php echo SessionManager::getCsrfToken(); ?>">
        <div class="form-group">
            <label for="u">用户名或邮箱</label>
            <input type="text" id="u" name="username_or_email" autocomplete="off" autofocus>
        </div>
        <div class="form-group">
            <label for="p">密码</label>
            <input type="password" id="p" name="password">
        </div>
        <button type="submit" class="btn-login">登 录</button>
    </form>
    <a href="/" class="back-link">返回前台</a>
</div>
</body>
</html>
