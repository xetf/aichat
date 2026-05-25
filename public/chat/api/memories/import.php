<?php

require_once __DIR__ . '/../bootstrap.php';

chatRequireMethod(['POST']);
$user = chatRequireUser();
$userId = (int)$user['id'];
$pdo = ChatDatabase::getInstance()->getPDO();
$memoryRepo = new ChatMemoryRepository($pdo);
$settingsRepo = new ChatSettingsRepository($pdo);

/**
 * 接收来源：
 *  A) multipart/form-data：file 字段（上传 .md / .txt / .json） + 可选 source_label / max_items
 *  B) application/json：{ text: "...", source_label?: "...", max_items?: 50 }
 *
 * 返回：
 *  { success: true, data: { created, skipped, items, truncated, raw_preview, provider } }
 */
try {
    $settingsRepo->ensureChatEnabled();

    $text = '';
    $sourceLabel = '';
    $maxItems = 50;

    $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($contentType, 'multipart/form-data') !== false) {
        if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
            Response::error('VALIDATION_FAILED', '请上传一个文件（form 字段名 file）', 400);
            exit;
        }
        $file = $_FILES['file'];
        if ((int)$file['error'] !== UPLOAD_ERR_OK) {
            Response::error('VALIDATION_FAILED', '文件上传失败（错误码 ' . (int)$file['error'] . '）', 400);
            exit;
        }
        $maxBytes = 10 * 1024 * 1024; // 10 MB（中文 1M 字符 UTF-8 ≈ 3MB，留足余量给最高 2M 字符配置）
        if ((int)$file['size'] > $maxBytes) {
            Response::error('VALIDATION_FAILED', '文件超过 10 MB 上限', 413);
            exit;
        }
        $originalName = (string)($file['name'] ?? 'imported');
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['md', 'markdown', 'txt', 'json'], true)) {
            Response::error('VALIDATION_FAILED', '仅支持 .md / .txt / .json 文件', 400);
            exit;
        }
        $contents = @file_get_contents($file['tmp_name']);
        if ($contents === false) {
            Response::error('SERVER_ERROR', '读取上传文件失败', 500);
            exit;
        }
        $text = chatNormalizeImportText($contents, $ext);
        $sourceLabel = $originalName;
        $maxItems = isset($_POST['max_items']) ? (int)$_POST['max_items'] : 50;
        if (!empty($_POST['source_label'])) {
            $sourceLabel = (string)$_POST['source_label'];
        }
    } else {
        $body = chatReadJsonBody();
        $text = trim((string)($body['text'] ?? ''));
        $sourceLabel = trim((string)($body['source_label'] ?? '直接粘贴'));
        $maxItems = isset($body['max_items']) ? (int)$body['max_items'] : 50;
    }

    if ($text === '') {
        Response::error('VALIDATION_FAILED', '导入内容为空', 400);
        exit;
    }

    $provider = $settingsRepo->getMemoryRuntimeProviderForUser($userId);
    if ($provider === null) {
        Response::error('CHAT_PROVIDER_NOT_CONFIGURED', '未配置可用的提供商，请先在后台设置中配置主提供商或记忆专用提供商', 500);
        exit;
    }

    $settings = $settingsRepo->getAll();
    $maxChars = ChatMemoryExtractor::clampMaxChars($settings['chat.memory_extractor_max_chars'] ?? ChatMemoryExtractor::DEFAULT_MAX_INPUT_CHARS);

    $client = new ChatAIClient($provider);
    $extractor = new ChatMemoryExtractor($client);
    $result = $extractor->extract($text, [
        'source_label' => $sourceLabel,
        'max_items' => $maxItems,
        'max_chars' => $maxChars,
    ]);

    if (!empty($result['error']) && empty($result['items'])) {
        Response::error('MEMORY_EXTRACT_FAILED', $result['error'], 502, AppConfig::isDebug() ? ['raw' => $result['raw'] ?? ''] : null);
        exit;
    }
    foreach ($result['items'] as &$item) {
        if (is_array($item)) {
            $item['governance_model'] = (string)($provider['model'] ?? '');
        }
    }
    unset($item);

    $origin = 'import:' . substr($sourceLabel !== '' ? $sourceLabel : 'paste', 0, 80);
    $bulk = $memoryRepo->bulkCreate($userId, $result['items'], $origin);

    // 新增的记忆立即向量化（如果配置了 embedding 提供商）；未启用 / 失败都不影响导入结果
    $embedding = chatTryIndexMemoryEmbeddings($settingsRepo, $memoryRepo, $userId, $bulk['rows']);

    Response::success([
        'created' => (int)$bulk['created'],
        'skipped' => (int)$bulk['skipped'],
        'items' => $bulk['rows'],
        'extracted' => count($result['items']),
        'truncated' => !empty($result['truncated']),
        'max_chars' => (int)($result['max_chars'] ?? $maxChars),
        'input_chars' => (int)($result['input_chars'] ?? 0),
        'embedding' => $embedding,
        'provider' => [
            'id' => (int)($provider['id'] ?? 0),
            'name' => (string)($provider['name'] ?? ''),
            'model' => (string)($provider['model'] ?? ''),
        ],
    ], '记忆导入完成');
} catch (InvalidArgumentException $e) {
    Response::error('VALIDATION_FAILED', $e->getMessage(), 400);
} catch (Throwable $e) {
    AppLogger::error('CHAT_MEMORY_IMPORT_FAILED', ['message' => $e->getMessage(), 'user_id' => $userId]);
    Response::error('SERVER_ERROR', '记忆导入失败：' . $e->getMessage(), 500, AppConfig::isDebug() ? $e->getMessage() : null);
}

/**
 * 把上传文件转成纯文本：
 *  - txt / md：原样
 *  - json：尝试递归打平为 "role: content" 行（兼容 ChatGPT 导出 conversations.json
 *    或自家 export 的简单结构）；解析失败回退原 JSON 文本。
 */
function chatNormalizeImportText(string $contents, string $ext): string {
    $contents = preg_replace('/\xEF\xBB\xBF/', '', $contents); // BOM
    if ($ext !== 'json') {
        return trim((string)$contents);
    }
    $decoded = json_decode((string)$contents, true);
    if (!is_array($decoded)) {
        return trim((string)$contents);
    }
    $lines = [];
    chatJsonFlatten($decoded, $lines);
    $text = implode("\n", $lines);
    return $text !== '' ? $text : trim((string)$contents);
}

function chatJsonFlatten($node, array &$lines): void {
    if (is_array($node)) {
        // 常见 ChatGPT 结构：{ mapping: { id: { message: { author:{role}, content:{parts:[...]} } } } }
        if (isset($node['author']) && isset($node['content'])) {
            $role = is_array($node['author']) ? (string)($node['author']['role'] ?? '') : (string)$node['author'];
            $content = $node['content'];
            $text = '';
            if (is_array($content) && isset($content['parts']) && is_array($content['parts'])) {
                $text = implode("\n", array_filter(array_map('strval', $content['parts']), 'strlen'));
            } elseif (is_string($content)) {
                $text = $content;
            }
            if (trim($text) !== '') {
                $lines[] = '[' . ($role !== '' ? $role : 'msg') . '] ' . trim($text);
                return;
            }
        }
        // 简单 { role, content }
        if (isset($node['role']) && isset($node['content']) && is_string($node['content'])) {
            $text = trim((string)$node['content']);
            if ($text !== '') {
                $lines[] = '[' . (string)$node['role'] . '] ' . $text;
                return;
            }
        }
        foreach ($node as $child) {
            chatJsonFlatten($child, $lines);
        }
    }
}
