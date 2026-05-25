<?php
/**
 * @file users_batch.php
 * @brief Admin API：用户批量操作（封禁/启用/删除/改名）
 * @method POST  {action, user_ids[], prefix?}
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../classes/Permission.php';
require_once __DIR__ . '/../classes/SessionManager.php';
require_once __DIR__ . '/../classes/Database.php';

Permission::requireRole(['content_admin', 'super_admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Response::error('METHOD_NOT_ALLOWED', '仅支持 POST', 405);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
$action = $input['action'] ?? '';
$userIds = $input['user_ids'] ?? [];
$prefix = trim($input['prefix'] ?? '');

if (!is_array($userIds) || empty($userIds)) {
    Response::error('INVALID_REQUEST', '请选择至少一个用户', 400);
    exit;
}
if (!in_array($action, ['ban', 'unban', 'delete', 'rename'])) {
    Response::error('INVALID_REQUEST', '不支持的操作: ' . $action, 400);
    exit;
}
if ($action === 'rename') {
    if ($prefix === '' || strlen($prefix) > 20) {
        Response::error('INVALID_REQUEST', '前缀不能为空且不超过 20 个字符', 400);
        exit;
    }
    if (!preg_match('/^[\x{4e00}-\x{9fa5}a-zA-Z0-9_]+$/u', $prefix)) {
        Response::error('INVALID_REQUEST', '前缀只能包含中英文、数字和下划线', 400);
        exit;
    }
}

$currentUserId = SessionManager::getUserId();
$currentRole = SessionManager::getRole();
$pdo = Database::getInstance()->getPDO();

// 过滤：排除当前操作者自己、非超管不可操作超管
$safeIds = [];
$skipped = [];
$placeholders = [];
$bindings = [];

foreach ($userIds as $id) {
    $id = (int)$id;
    if ($id <= 0) { $skipped[] = ['id' => $id, 'reason' => '无效ID']; continue; }
    if ($id === $currentUserId) { $skipped[] = ['id' => $id, 'reason' => '不能操作自己']; continue; }
    $safeIds[] = $id;
    $placeholders[] = ':id' . $id;
    $bindings[':id' . $id] = $id;
}

if (empty($safeIds)) {
    Response::success(['done' => 0, 'skipped' => $skipped], '没有可操作的用户');
    exit;
}

// 检查权限：非超管不能操作 super_admin
if ($currentRole !== 'super_admin') {
    $inClause = implode(',', $placeholders);
    $superIds = $pdo->prepare("SELECT id FROM users WHERE id IN ({$inClause}) AND role = 'super_admin'");
    $superIds->execute($bindings);
    $superList = $superIds->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($superList)) {
        foreach ($superList as $sid) {
            $skipped[] = ['id' => (int)$sid, 'reason' => '无权操作超管'];
        }
        $safeIds = array_diff($safeIds, $superList);
        if (empty($safeIds)) {
            Response::success(['done' => 0, 'skipped' => $skipped], '无权操作所选用户');
            exit;
        }
    }
}

$pdo->beginTransaction();

try {
    $done = 0;

    if ($action === 'ban' || $action === 'unban') {
        $newStatus = $action === 'ban' ? 'disabled' : 'active';
        $inClause = implode(',', array_map(function ($id) { return ':uid' . $id; }, $safeIds));
        $params = [':s' => $newStatus, ':now' => app_now()];
        foreach ($safeIds as $id) { $params[':uid' . $id] = $id; }
        $stmt = $pdo->prepare("UPDATE users SET status = :s, updated_at = :now WHERE id IN ({$inClause})");
        $stmt->execute($params);
        $done = $stmt->rowCount();
    } elseif ($action === 'delete') {
        foreach ($safeIds as $id) {
            $pdo->prepare("DELETE FROM users WHERE id = :id")->execute([':id' => $id]);
            if ($pdo->query("SELECT changes()")->fetchColumn() > 0) {
                $done++;
            } else {
                $skipped[] = ['id' => $id, 'reason' => '不存在'];
            }
        }
    } elseif ($action === 'rename') {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        foreach ($safeIds as $id) {
            $suffix = '';
            for ($i = 0; $i < 5; $i++) {
                $suffix .= $chars[random_int(0, strlen($chars) - 1)];
            }
            $newName = $prefix . '_' . $suffix;
            // 确保唯一：最多重试 10 次
            for ($retry = 0; $retry < 10; $retry++) {
                $check = $pdo->prepare("SELECT id FROM users WHERE display_name = :dn AND id != :id");
                $check->execute([':dn' => $newName, ':id' => $id]);
                if (!$check->fetch()) break;
                $suffix = '';
                for ($i = 0; $i < 5; $i++) {
                    $suffix .= $chars[random_int(0, strlen($chars) - 1)];
                }
                $newName = $prefix . '_' . $suffix;
            }
            $pdo->prepare("UPDATE users SET display_name = :dn, updated_at = :now WHERE id = :id")
               ->execute([':dn' => $newName, ':id' => $id, ':now' => app_now()]);
            $done++;
        }
    }

    $pdo->commit();

    AppLogger::info('USERS_BATCH_' . strtoupper($action), [
        'operator' => $currentUserId,
        'count'    => $done,
        'user_ids' => $safeIds,
        'skipped'  => $skipped,
    ]);

    Response::success([
        'done'    => $done,
        'skipped' => $skipped,
    ], "批量操作完成，成功 {$done} 个" . (count($skipped) ? '，跳过 ' . count($skipped) . ' 个' : ''));
} catch (Exception $e) {
    $pdo->rollBack();
    AppLogger::error('USERS_BATCH_ERROR', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '批量操作失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}
