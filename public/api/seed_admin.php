<?php
/**
 * @file seed_admin.php
 * @brief 种子脚本：创建默认管理员账号（仅开发环境）
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 用法: php api/seed_admin.php
 *       php api/seed_admin.php --force  (强制重置)
 *
 * 管理员密码从 .env 的 ADMIN_INITIAL_PASSWORD 读取，未配置则使用默认值 'admin123'
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/classes/Database.php';

// 仅允许在命令行运行
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    Response::error('FORBIDDEN', '此脚本仅允许命令行执行', 403);
    exit;
}

$force = in_array('--force', $argv) || in_array('-f', $argv);

$db = Database::getInstance();
$pdo = $db->getPDO();

// 检查管理员是否存在
$existingAdmin = $pdo->query("SELECT id, username, role FROM users WHERE username = 'admin' LIMIT 1")->fetch();
$existingSuperAdmin = $pdo->query("SELECT id, username, role FROM users WHERE role = 'super_admin' LIMIT 1")->fetch();

if ($existingSuperAdmin && !$existingAdmin && !$force) {
    echo "超级管理员已存在: id={$existingSuperAdmin['id']}, username={$existingSuperAdmin['username']}\n";
    echo "未创建默认 admin 账号；如需创建/重置种子账号，请加 --force 参数\n";
    exit(0);
}

if ($existingAdmin && !$force) {
    echo "默认管理员已存在: id={$existingAdmin['id']}, username={$existingAdmin['username']}\n";
    echo "如需重置默认 admin 账号请加 --force 参数\n";
    exit(0);
}

// 从环境变量读取初始密码
$password = AppConfig::get('ADMIN_INITIAL_PASSWORD', 'admin123');
$passwordHash = password_hash($password, PASSWORD_DEFAULT);

try {
    if ($existingAdmin && $force) {
        $stmt = $pdo->prepare("UPDATE users SET password_hash = ?, role = 'super_admin', status = 'active', updated_at = ? WHERE username = 'admin'");
        $stmt->execute([$passwordHash, app_now()]);
        echo "默认 admin 账号密码已重置\n";
    } else {
        $pdo->exec("
            INSERT INTO users (username, email, password_hash, display_name, role, status)
            VALUES ('admin', 'admin@marx-nexus.local', '{$passwordHash}', '系统管理员', 'super_admin', 'active')
        ");
        echo "默认管理员创建成功:\n";
    }
    echo "  用户名: admin\n";
    echo "  密码: {$password}\n";
    echo "  角色: super_admin\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
