<?php

require_once __DIR__ . '/../bootstrap.php';
require_once API_DIR . '/classes/Permission.php';

chatRequireMethod(['GET']);
Permission::requireSuperAdmin();

try {
    $chatPdo = ChatDatabase::getInstance()->getPDO();
    $mainPdo = Database::getInstance()->getPDO();
    $settingsRepo = new ChatSettingsRepository($chatPdo);
    $settings = $settingsRepo->getAll();
    $today = app_today();
    $dailyLimit = (int)($settings['chat.daily_user_limit'] ?? 50);
    $eventsPage = max(1, (int)($_GET['events_page'] ?? $_GET['page'] ?? 1));
    $eventsPerPage = max(10, min(50, (int)($_GET['events_per_page'] ?? 30)));
    $memoryPage = max(1, (int)($_GET['memory_page'] ?? 1));
    $memoryPerPage = 5;
    $chatPdo->exec('DELETE FROM chat_usage_events WHERE id NOT IN (SELECT id FROM chat_usage_events ORDER BY id DESC LIMIT 300)');
    $chatPdo->exec("DELETE FROM chat_generation_runs
        WHERE status NOT IN ('running', 'stopping')
          AND run_id NOT IN (SELECT run_id FROM chat_generation_runs ORDER BY updated_at DESC LIMIT 300)");

    $todayCallsStmt = $chatPdo->prepare('SELECT COALESCE(SUM(call_count), 0) FROM chat_usage_daily WHERE stat_date = :stat_date');
    $todayCallsStmt->execute([':stat_date' => $today]);
    $todayCalls = (int)$todayCallsStmt->fetchColumn();

    $todayUsersStmt = $chatPdo->prepare('SELECT COUNT(DISTINCT user_id) FROM chat_usage_daily WHERE stat_date = :stat_date AND user_id IS NOT NULL');
    $todayUsersStmt->execute([':stat_date' => $today]);
    $todayUsers = (int)$todayUsersStmt->fetchColumn();

    $totalCalls = (int)$chatPdo->query('SELECT COALESCE(SUM(call_count), 0) FROM chat_usage_totals')->fetchColumn();
    $eventCalls = (int)$chatPdo->query('SELECT COUNT(*) FROM chat_usage_events')->fetchColumn();

    $topModelStmt = $chatPdo->query("SELECT model, provider_name, COUNT(*) AS calls FROM chat_usage_events WHERE model <> '' GROUP BY model, provider_name ORDER BY calls DESC, model ASC LIMIT 1");
    $topModel = $topModelStmt ? ($topModelStmt->fetch(PDO::FETCH_ASSOC) ?: null) : null;

    $todayRows = [];
    $todayStmt = $chatPdo->prepare('SELECT user_id, SUM(call_count) AS calls FROM chat_usage_daily WHERE stat_date = :stat_date AND user_id IS NOT NULL GROUP BY user_id');
    $todayStmt->execute([':stat_date' => $today]);
    foreach ($todayStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $uid = (int)$row['user_id'];
        $todayRows[$uid] = (int)$row['calls'];
    }

    $totalRows = [];
    $totalStmt = $chatPdo->query('SELECT user_id, SUM(call_count) AS calls FROM chat_usage_totals WHERE user_id IS NOT NULL GROUP BY user_id');
    foreach (($totalStmt ? $totalStmt->fetchAll(PDO::FETCH_ASSOC) : []) ?: [] as $row) {
        $uid = (int)$row['user_id'];
        $totalRows[$uid] = (int)$row['calls'];
    }

    $latestRows = [];
    $latestStmt = $chatPdo->query("SELECT e.* FROM chat_usage_events e INNER JOIN (SELECT user_id, MAX(id) AS max_id FROM chat_usage_events GROUP BY user_id) latest ON latest.max_id = e.id ORDER BY e.created_at DESC");
    foreach (($latestStmt ? $latestStmt->fetchAll(PDO::FETCH_ASSOC) : []) ?: [] as $row) {
        $uid = (int)$row['user_id'];
        $latestRows[$uid] = $row;
    }

    $userIds = array_values(array_unique(array_merge(array_keys($todayRows), array_keys($totalRows), array_keys($latestRows))));
    sort($userIds);
    $users = loadUsageUsers($mainPdo, $userIds);

    $userUsage = [];
    foreach ($userIds as $uid) {
        if ($uid <= 0) {
            continue;
        }
        $latest = $latestRows[$uid] ?? null;
        $todayUsed = (int)($todayRows[$uid] ?? 0);
        $totalUsed = (int)($totalRows[$uid] ?? 0);
        $limitPercent = $dailyLimit > 0 ? min(100, (int)round($todayUsed * 100 / $dailyLimit)) : 0;
        $userInfo = $users[$uid] ?? null;
        $userUsage[] = [
            'user_id' => $uid,
            'username' => (string)($userInfo['username'] ?? ('用户 #' . $uid)),
            'display_name' => (string)($userInfo['display_name'] ?? ''),
            'role' => (string)($userInfo['role'] ?? ''),
            'status' => (string)($userInfo['status'] ?? ''),
            'today_calls' => $todayUsed,
            'total_calls' => $totalUsed,
            'daily_limit' => $dailyLimit,
            'daily_limit_percent' => $limitPercent,
            'last_model' => $latest !== null && (string)($latest['model'] ?? '') !== '' ? (string)$latest['model'] : '',
            'last_provider' => $latest !== null ? (string)($latest['provider_name'] ?? '') : '',
            'last_call_type' => $latest !== null ? (string)($latest['call_type'] ?? '') : '',
            'last_call_status' => $latest !== null ? (string)($latest['status'] ?? '') : '',
            'last_call_at' => $latest !== null ? (string)($latest['created_at'] ?? '') : '',
            'has_model_detail' => $latest !== null && (string)($latest['model'] ?? '') !== '',
        ];
    }
    usort($userUsage, function (array $a, array $b): int {
        if ($a['today_calls'] !== $b['today_calls']) {
            return $b['today_calls'] <=> $a['today_calls'];
        }
        if ($a['total_calls'] !== $b['total_calls']) {
            return $b['total_calls'] <=> $a['total_calls'];
        }
        return $a['user_id'] <=> $b['user_id'];
    });

    $modelUsage = [];
    $modelStmt = $chatPdo->prepare("SELECT provider_id, provider_name, provider_type, model, call_type, COUNT(*) AS total_calls, SUM(CASE WHEN stat_date = :stat_date THEN 1 ELSE 0 END) AS today_calls, COUNT(DISTINCT user_id) AS user_count, MAX(created_at) AS last_call_at FROM chat_usage_events GROUP BY provider_id, provider_name, provider_type, model, call_type ORDER BY total_calls DESC, today_calls DESC, model ASC");
    $modelStmt->execute([':stat_date' => $today]);
    foreach ($modelStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $modelUsage[] = [
            'provider_id' => (int)$row['provider_id'],
            'provider_name' => (string)$row['provider_name'],
            'provider_type' => (string)$row['provider_type'],
            'model' => (string)$row['model'],
            'call_type' => (string)$row['call_type'],
            'today_calls' => (int)$row['today_calls'],
            'total_calls' => (int)$row['total_calls'],
            'user_count' => (int)$row['user_count'],
            'last_call_at' => (string)$row['last_call_at'],
        ];
    }

    $recentEvents = [];
    $eventPages = max(1, (int)ceil(max(0, $eventCalls) / $eventsPerPage));
    $eventsPage = min($eventsPage, $eventPages);
    $eventsOffset = ($eventsPage - 1) * $eventsPerPage;
    $recentStmt = $chatPdo->prepare('SELECT id, user_id, conversation_id, message_id, provider_name, provider_type, model, call_type, status, prompt_tokens, completion_tokens, total_tokens, created_at FROM chat_usage_events ORDER BY id DESC LIMIT :limit OFFSET :offset');
    $recentStmt->bindValue(':limit', $eventsPerPage, PDO::PARAM_INT);
    $recentStmt->bindValue(':offset', $eventsOffset, PDO::PARAM_INT);
    $recentStmt->execute();
    $recentRows = $recentStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $eventUserIds = [];
    foreach ($recentRows as $row) {
        $eventUserIds[] = (int)$row['user_id'];
    }
    $missingEventUserIds = array_values(array_diff(array_unique($eventUserIds), array_keys($users)));
    if (!empty($missingEventUserIds)) {
        $users = $users + loadUsageUsers($mainPdo, $missingEventUserIds);
    }
    foreach ($recentRows as $row) {
        $uid = (int)$row['user_id'];
        $userInfo = $users[$uid] ?? null;
        $recentEvents[] = [
            'id' => (int)$row['id'],
            'user_id' => $uid,
            'username' => (string)($userInfo['username'] ?? ('用户 #' . $uid)),
            'conversation_id' => (int)$row['conversation_id'],
            'message_id' => (int)$row['message_id'],
            'provider_name' => (string)$row['provider_name'],
            'provider_type' => (string)$row['provider_type'],
            'model' => (string)$row['model'],
            'call_type' => (string)$row['call_type'],
            'status' => (string)$row['status'],
            'prompt_tokens' => (int)$row['prompt_tokens'],
            'completion_tokens' => (int)$row['completion_tokens'],
            'total_tokens' => (int)$row['total_tokens'],
            'created_at' => (string)$row['created_at'],
        ];
    }

    $memoryDiagnostics = buildMemoryDiagnostics($chatPdo, $mainPdo, $memoryPage, $memoryPerPage);

    Response::success([
        'summary' => [
            'today_calls' => $todayCalls,
            'today_users' => $todayUsers,
            'total_calls' => $totalCalls,
            'event_calls' => $eventCalls,
            'most_used_model' => $topModel ? (string)$topModel['model'] : '',
            'most_used_provider' => $topModel ? (string)$topModel['provider_name'] : '',
            'most_used_model_calls' => $topModel ? (int)$topModel['calls'] : 0,
            'daily_limit' => $dailyLimit,
            'stat_date' => $today,
        ],
        'users' => $userUsage,
        'models' => $modelUsage,
        'recent_events' => $recentEvents,
        'recent_events_pagination' => [
            'page' => $eventsPage,
            'per_page' => $eventsPerPage,
            'total' => $eventCalls,
            'total_pages' => $eventPages,
        ],
        'memory_diagnostics' => $memoryDiagnostics['rows'],
        'memory_diagnostics_pagination' => $memoryDiagnostics['pagination'],
        'historical_notice' => $eventCalls < $totalCalls,
    ]);
} catch (Throwable $e) {
    AppLogger::error('CHAT_ADMIN_USAGE_FAILED', ['message' => $e->getMessage()]);
    Response::error('SERVER_ERROR', '调用监控加载失败，请稍后重试', 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

function loadUsageUsers(PDO $pdo, array $ids): array {
    $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), function (int $id): bool {
        return $id > 0;
    }));
    if (empty($ids)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, username, display_name, role, status FROM users WHERE id IN ($placeholders)");
    foreach ($ids as $index => $id) {
        $stmt->bindValue($index + 1, $id, PDO::PARAM_INT);
    }
    $stmt->execute();
    $map = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $map[(int)$row['id']] = $row;
    }
    return $map;
}

function buildMemoryDiagnostics(PDO $chatPdo, PDO $mainPdo, int $page, int $perPage): array {
    $perPage = max(1, min(20, $perPage));
    $page = max(1, $page);
    $stmt = $chatPdo->query("SELECT run_id, conversation_id, assistant_message_id, user_id, status, metadata, created_at, updated_at
        FROM chat_generation_runs
        ORDER BY updated_at DESC
        LIMIT 300");
    $diagnosticRows = [];
    foreach (($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []) ?: [] as $row) {
        $meta = json_decode((string)($row['metadata'] ?? '{}'), true);
        if (!is_array($meta) || !isset($meta['memory_context']) || !is_array($meta['memory_context'])) {
            continue;
        }
        $memory = $meta['memory_context'];
        $request = is_array($meta['outbound_request'] ?? null) ? $meta['outbound_request'] : [];
        $diagnosticRows[] = [
            'run_id' => (string)$row['run_id'],
            'run_id_short' => substr((string)$row['run_id'], 0, 8),
            'conversation_id' => (int)$row['conversation_id'],
            'assistant_message_id' => (int)($row['assistant_message_id'] ?? 0),
            'user_id' => (int)$row['user_id'],
            'status' => (string)$row['status'],
            'model' => (string)($meta['model'] ?? ''),
            'provider_name' => (string)($meta['provider_name'] ?? ''),
            'mode' => (string)($meta['mode'] ?? ''),
            'created_at' => (string)$row['created_at'],
            'updated_at' => (string)$row['updated_at'],
            'retrieval' => (string)($memory['retrieval'] ?? ''),
            'fallback_reason' => (string)($memory['fallback_reason'] ?? $memory['skipped_reason'] ?? ''),
            'skipped_reason' => (string)($memory['skipped_reason'] ?? ''),
            'embedding_model' => (string)($memory['embedding_model'] ?? ''),
            'candidate_count' => (int)($memory['candidate_count'] ?? 0),
            'scored_count' => (int)($memory['scored_count'] ?? 0),
            'selected_count' => (int)($memory['selected_count'] ?? 0),
            'packed_count' => (int)($memory['packed_count'] ?? 0),
            'injected_count' => (int)($memory['injected_count'] ?? 0),
            'dropped_by_budget' => (int)($memory['dropped_by_budget'] ?? 0),
            'vector_picked_count' => (int)($memory['vector_picked_count'] ?? 0),
            'fallback_extra_count' => (int)($memory['fallback_extra_count'] ?? 0),
            'system_messages_before_merge' => (int)($meta['context_system_messages_before_merge'] ?? 0),
            'system_messages_after_merge' => (int)($meta['context_system_messages_after_merge'] ?? 0),
            'system_messages_merged' => !empty($meta['context_system_messages_merged']),
            'prompt_tokens_estimate' => (int)($request['prompt_tokens_estimate'] ?? 0),
        ];
    }

    $total = count($diagnosticRows);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;
    $rows = array_slice($diagnosticRows, $offset, $perPage);

    $userIds = [];
    foreach ($rows as $row) {
        $userIds[] = (int)$row['user_id'];
    }
    $users = loadUsageUsers($mainPdo, $userIds);
    foreach ($rows as &$row) {
        $uid = (int)$row['user_id'];
        $row['username'] = (string)($users[$uid]['username'] ?? ('用户 #' . $uid));
        $row['display_name'] = (string)($users[$uid]['display_name'] ?? '');
    }
    unset($row);

    return [
        'rows' => $rows,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => $totalPages,
            'retention' => 300,
        ],
    ];
}
