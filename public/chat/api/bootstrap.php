<?php

require_once __DIR__ . '/../../api/bootstrap.php';
require_once API_DIR . '/classes/SessionManager.php';
require_once API_DIR . '/classes/AuthService.php';
require_once API_DIR . '/classes/Database.php';
require_once __DIR__ . '/../classes/ChatDatabase.php';
require_once __DIR__ . '/../classes/ChatConversationRepository.php';
require_once __DIR__ . '/../classes/ChatArchiveCategoryRepository.php';
require_once __DIR__ . '/../classes/ChatMessageRepository.php';
require_once __DIR__ . '/../classes/ChatSettingsRepository.php';
require_once __DIR__ . '/../classes/ChatProviderEndpointResolver.php';
require_once __DIR__ . '/../classes/ChatMigrationRunner.php';
require_once __DIR__ . '/../classes/ChatGenerationRunRepository.php';
require_once __DIR__ . '/../classes/ChatAgentRunRepository.php';
require_once __DIR__ . '/../classes/ChatToolRepository.php';
require_once __DIR__ . '/../classes/ChatToolRunRepository.php';
require_once __DIR__ . '/../classes/ChatToolExecutorInterface.php';
require_once __DIR__ . '/../classes/ChatToolRegistry.php';
require_once __DIR__ . '/../classes/ChatToolSchemaValidator.php';
require_once __DIR__ . '/../classes/ChatGeneratedFileRepository.php';
require_once __DIR__ . '/../classes/ChatGeneratedFileStorageService.php';
require_once __DIR__ . '/../classes/ChatDocxBuilder.php';
require_once __DIR__ . '/../classes/ChatXlsxBuilder.php';
require_once __DIR__ . '/../classes/ChatPptxBuilder.php';
require_once __DIR__ . '/../classes/ChatSkillRepository.php';
require_once __DIR__ . '/../classes/ChatWebSearchAdapter.php';
require_once __DIR__ . '/../classes/ChatLocalToolExecutor.php';
require_once __DIR__ . '/../classes/ChatHttpToolExecutor.php';
require_once __DIR__ . '/../classes/ChatMcpToolExecutor.php';
require_once __DIR__ . '/../classes/ChatToolOrchestrator.php';
require_once __DIR__ . '/../classes/ChatAgentOrchestrator.php';
require_once __DIR__ . '/../classes/ChatMemoryGovernance.php';
require_once __DIR__ . '/../classes/ChatMemoryRepository.php';
require_once __DIR__ . '/../classes/ChatMemoryV2Database.php';
require_once __DIR__ . '/../classes/ChatMemoryV2Store.php';
require_once __DIR__ . '/../classes/ChatMemoryV2ChangeLogRepository.php';
require_once __DIR__ . '/../classes/ChatMemoryV2SuggestionRepository.php';
require_once __DIR__ . '/../classes/ChatMemoryV2SuggestionApplyService.php';
require_once __DIR__ . '/../classes/ChatMemoryV2JobRepository.php';
require_once __DIR__ . '/../classes/ChatMemoryV2SemanticReviewService.php';
require_once __DIR__ . '/../classes/ChatMemoryV2EmbeddingService.php';
require_once __DIR__ . '/../classes/ChatMemoryV2MigrationService.php';
require_once __DIR__ . '/../classes/ChatMemoryV2CleanupService.php';
require_once __DIR__ . '/../classes/ChatMemoryAdminInspector.php';
require_once __DIR__ . '/../classes/ChatGlobalPromptRepository.php';
require_once __DIR__ . '/../classes/ChatAIClient.php';
require_once __DIR__ . '/../classes/ChatStreamDiagnostics.php';
require_once __DIR__ . '/../classes/ChatContextTime.php';
require_once __DIR__ . '/../classes/ChatContextFormatter.php';
require_once __DIR__ . '/../classes/ChatSummaryHistoryGuard.php';
require_once __DIR__ . '/../classes/ChatSummaryChunkRepository.php';
require_once __DIR__ . '/../classes/ChatContextBuilder.php';
require_once __DIR__ . '/../classes/ChatContextInspector.php';
require_once __DIR__ . '/../classes/ChatTitleService.php';
require_once __DIR__ . '/../classes/ChatSummaryService.php';
require_once __DIR__ . '/../classes/ChatMemoryExtractor.php';
require_once __DIR__ . '/../classes/ChatMemoryClassifier.php';
require_once __DIR__ . '/../classes/ChatTokenizer.php';
require_once __DIR__ . '/../classes/ChatEmbeddingClient.php';
require_once __DIR__ . '/../classes/ChatMemoryEmbeddingService.php';
require_once __DIR__ . '/../classes/ChatMemoryAutoExtractor.php';
require_once __DIR__ . '/../classes/ChatImageStorageService.php';
require_once __DIR__ . '/../classes/ChatImageGenerationService.php';
require_once __DIR__ . '/../classes/ChatUsageLedger.php';

function chatRequireMethod(array $methods): void {
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', $methods, true)) {
        Response::error('METHOD_NOT_ALLOWED', '请求方法不支持', 405);
        exit;
    }
}

function chatRequireUser(): array {
    SessionManager::start();
    $userId = SessionManager::getUserId();
    if ($userId === null) {
        Response::error('AUTH_REQUIRED', '请先登录', 401);
        exit;
    }

    $user = AuthService::getUserById((int)$userId, true);
    if ($user === null) {
        SessionManager::logout();
        Response::error('AUTH_REQUIRED', '会话已失效，请重新登录', 401);
        exit;
    }
    if (($user['status'] ?? '') !== 'active') {
        SessionManager::logout();
        Response::error('AUTH_REQUIRED', '账户已被禁用', 401);
        exit;
    }
    chatRequireCsrf();
    return $user;
}

function chatRequireCsrf(): void {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    if ($token === null) {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== false) {
            $raw = chatRawBody();
            if ($raw !== '') {
                $body = json_decode($raw, true);
                if (is_array($body)) {
                    $token = $body['csrf_token'] ?? $body['_csrf_token'] ?? null;
                }
            }
        }
    }
    if ($token === null) {
        $token = $_POST['_csrf_token'] ?? null;
    }
    if ($token !== null && !is_string($token)) {
        $token = null;
    }

    if (!SessionManager::validateCsrf($token)) {
        AppLogger::warning('CHAT_CSRF_VALIDATION_FAILED', [
            'user_id' => SessionManager::getUserId(),
            'method' => $method,
            'uri' => $_SERVER['REQUEST_URI'] ?? '',
        ]);
        Response::error('CSRF_FAILED', '安全验证失败，请刷新页面后重试', 403);
        exit;
    }
}

function chatRawBody(): string {
    if (!array_key_exists('__chat_raw_body', $GLOBALS)) {
        $raw = file_get_contents('php://input');
        $GLOBALS['__chat_raw_body'] = $raw === false ? '' : $raw;
    }
    return (string)$GLOBALS['__chat_raw_body'];
}

function chatReadJsonBody(): array {
    $raw = chatRawBody();
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        Response::error('INVALID_JSON', '请求体必须是有效 JSON', 400);
        exit;
    }
    return $data;
}

function chatStartStream(): void {
    @ignore_user_abort(true);
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    @ini_set('zlib.output_compression', '0');
    @ini_set('output_buffering', 'off');
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache, no-transform');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');
    while (ob_get_level() > 0) {
        if (!@ob_end_flush()) {
            break;
        }
    }
    @ob_implicit_flush(true);
}

function chatSendEvent(string $event, array $data): bool {
    if (function_exists('connection_aborted') && connection_aborted()) {
        return false;
    }
    $diagTurnId = isset($GLOBALS['chat_stream_diagnostics_turn_id']) ? (string)$GLOBALS['chat_stream_diagnostics_turn_id'] : '';
    if ($diagTurnId !== '') {
        ChatStreamDiagnostics::log($diagTurnId, 'sse_out', [
            'event' => $event,
            'data_keys' => array_keys($data),
            'text' => isset($data['text']) && is_string($data['text']) ? ChatStreamDiagnostics::textSummary($data['text']) : null,
            'reply' => isset($data['reply']) && is_string($data['reply']) ? ChatStreamDiagnostics::textSummary($data['reply'], 4000) : null,
            'reasoning' => isset($data['reasoning']) && is_string($data['reasoning']) ? ChatStreamDiagnostics::textSummary($data['reasoning'], 4000) : null,
            'assistant_message_id' => isset($data['assistant_message']['id']) ? (int)$data['assistant_message']['id'] : null,
        ]);
    }
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n\n";
    @ob_flush();
    @flush();
    return !(function_exists('connection_aborted') && connection_aborted());
}

/**
 * 给一组刚写入的记忆 rows 触发 embedding 写入。
 *  - 没配 embedding provider → 静默跳过
 *  - LLM 失败 → 仅记录日志，不抛
 * 返回 indexBatch 的结果（或 null 表示未启用）。
 */
function chatTryIndexMemoryEmbeddings(ChatSettingsRepository $settingsRepo, ChatMemoryRepository $memoryRepo, int $userId, array $rows): ?array {
    if (empty($rows)) {
        return null;
    }
    try {
        $provider = $settingsRepo->getEmbeddingRuntimeProviderForUser($userId);
        if ($provider === null) {
            return null;
        }
        $client = new ChatEmbeddingClient($provider);
        $svc = new ChatMemoryEmbeddingService($memoryRepo, $client);
        return $svc->indexBatch($userId, $rows);
    } catch (Throwable $e) {
        AppLogger::warning('CHAT_MEMORY_EMBED_INDEX_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
        return null;
    }
}
