<?php

class ChatImageStorageService {
    private const MAX_IMAGE_BYTES = 20971520;

    private PDO $pdo;
    private string $baseDir;

    public function __construct(PDO $pdo, ?string $baseDir = null) {
        $this->pdo = $pdo;
        $this->baseDir = $baseDir ?: APP_PRIVATE_ROOT . '/data/chat-images';
        $this->ensureDirectory($this->baseDir, 'Image storage', false);
    }

    public function localizeAttachments(array $attachments, int $userId, int $conversationId, int $messageId, string $role, string $source): array {
        $out = [];
        $index = 1;
        foreach ($attachments as $att) {
            if (!is_array($att) || ($att['kind'] ?? '') !== 'image') {
                $out[] = $att;
                continue;
            }
            if (!empty($att['asset_id'])) {
                $att['url'] = $att['url'] ?? $this->assetUrl((int)$att['asset_id']);
                $out[] = $att;
                $index++;
                continue;
            }
            try {
                $name = (string)($att['name'] ?? ('image-' . $index . '.png'));
                $revisedPrompt = (string)($att['revised_prompt'] ?? '');
                if (!empty($att['data_url'])) {
                    $asset = $this->storeDataUrl($userId, $conversationId, $messageId, $role, (string)$att['data_url'], [
                        'source' => $source,
                        'original_name' => $name,
                        'index' => $index,
                        'revised_prompt' => $revisedPrompt,
                        'metadata' => is_array($att['metadata'] ?? null) ? $att['metadata'] : [],
                    ]);
                    $out[] = $this->attachmentFromAsset($asset, $revisedPrompt);
                } elseif (!empty($att['url'])) {
                    $asset = $this->storeRemoteUrl($userId, $conversationId, $messageId, $role, (string)$att['url'], [
                        'source' => $source,
                        'original_name' => $name,
                        'index' => $index,
                        'revised_prompt' => $revisedPrompt,
                        'metadata' => is_array($att['metadata'] ?? null) ? $att['metadata'] : [],
                    ]);
                    $out[] = $this->attachmentFromAsset($asset, $revisedPrompt);
                } else {
                    $out[] = $att;
                }
            } catch (Throwable $e) {
                if (class_exists('AppLogger')) {
                    AppLogger::warning('CHAT_IMAGE_LOCALIZE_FAILED', ['message' => $e->getMessage(), 'message_id' => $messageId, 'user_id' => $userId]);
                }
                if (!empty($att['url'])) {
                    $att['remote_url'] = $att['url'];
                }
                $att['_localize_error'] = $e->getMessage();
                $out[] = $att;
            }
            $index++;
        }
        return $out;
    }

    public function localizeMarkdownImages(string $content, int $userId, int $conversationId, int $messageId, string $role = 'assistant', string $source = 'markdown_image', array $metadata = []): array {
        $attachments = [];
        $index = 1;
        $updated = preg_replace_callback('/!\[([^\]]*)\]\((data:image\/[^\s)]+|https?:\/\/[^\s)]+)\)/i', function (array $m) use (&$attachments, &$index, $userId, $conversationId, $messageId, $role, $source, $metadata) {
            $alt = trim((string)$m[1]);
            $src = (string)$m[2];
            try {
                if (stripos($src, 'data:image/') === 0) {
                    $asset = $this->storeDataUrl($userId, $conversationId, $messageId, $role, $src, [
                        'source' => $source,
                        'original_name' => $alt !== '' ? $alt : ('markdown-image-' . $index . '.png'),
                        'index' => $index,
                        'metadata' => $metadata,
                    ]);
                } else {
                    $asset = $this->storeRemoteUrl($userId, $conversationId, $messageId, $role, $src, [
                        'source' => $source,
                        'original_name' => $alt !== '' ? $alt : basename(parse_url($src, PHP_URL_PATH) ?: ('markdown-image-' . $index . '.png')),
                        'index' => $index,
                        'metadata' => $metadata,
                    ]);
                }
                $attachment = $this->attachmentFromAsset($asset);
                $attachments[] = $attachment;
                $index++;
                return '![' . $alt . '](' . $attachment['url'] . ')';
            } catch (Throwable $e) {
                if (class_exists('AppLogger')) {
                    AppLogger::warning('CHAT_MARKDOWN_IMAGE_LOCALIZE_FAILED', ['message' => $e->getMessage(), 'message_id' => $messageId, 'user_id' => $userId]);
                }
                return $m[0];
            }
        }, $content);

        return [
            'content' => is_string($updated) ? $updated : $content,
            'attachments' => $attachments,
        ];
    }

    public function storeDataUrl(int $userId, int $conversationId, int $messageId, string $role, string $dataUrl, array $options = []): array {
        if (!preg_match('/^data:(image\/[a-zA-Z0-9.+-]+);base64,(.+)$/s', $dataUrl, $m)) {
            throw new InvalidArgumentException('图片 data URL 格式无效');
        }
        $binary = base64_decode($m[2], true);
        if ($binary === false) {
            throw new InvalidArgumentException('图片 base64 解码失败');
        }
        return $this->storeBinary($userId, $conversationId, $messageId, $role, $binary, strtolower($m[1]), $options);
    }

    public function storeBase64(int $userId, int $conversationId, int $messageId, string $role, string $base64, array $options = []): array {
        $binary = base64_decode($base64, true);
        if ($binary === false) {
            throw new InvalidArgumentException('图片 base64 解码失败');
        }
        return $this->storeBinary($userId, $conversationId, $messageId, $role, $binary, (string)($options['mime'] ?? 'image/png'), $options);
    }

    public function storeRemoteUrl(int $userId, int $conversationId, int $messageId, string $role, string $url, array $options = []): array {
        $this->validatePublicHttpUrl($url);
        $download = $this->download($url);
        $options['remote_url'] = $url;
        return $this->storeBinary($userId, $conversationId, $messageId, $role, $download['body'], $download['mime'], $options);
    }

    public function findAssetForUser(int $id, int $userId): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM chat_image_assets WHERE id = :id AND user_id = :user_id AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function absolutePath(array $asset): string {
        $relative = ltrim(str_replace(['\\', '..'], ['/', ''], (string)($asset['relative_path'] ?? '')), '/');
        $base = realpath($this->baseDir);
        if ($base === false) {
            throw new RuntimeException('图片存储目录不存在');
        }
        $path = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $real = realpath($path);
        if ($real !== false && $real !== $base && strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
            throw new RuntimeException('图片路径无效');
        }
        return $real !== false ? $real : $path;
    }

    public function assetUrl(int $id): string {
        return '/chat/api/image.php?id=' . rawurlencode((string)$id);
    }

    public function findAssetsForUser(array $ids, int $userId): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function (int $id): bool {
            return $id > 0;
        })));
        if (empty($ids)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM chat_image_assets WHERE user_id = ? AND deleted_at IS NULL AND id IN ({$placeholders}) ORDER BY id ASC");
        $stmt->execute(array_merge([$userId], $ids));
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function findRecentAssetsForConversation(int $userId, int $conversationId, int $limit = 1): array {
        $limit = max(1, min(6, $limit));
        $stmt = $this->pdo->prepare("SELECT * FROM chat_image_assets
            WHERE user_id = :user_id AND conversation_id = :conversation_id AND deleted_at IS NULL
            ORDER BY id DESC
            LIMIT {$limit}");
        $stmt->execute([':user_id' => $userId, ':conversation_id' => $conversationId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function modelAttachmentFromAsset(array $asset): array {
        $path = $this->absolutePath($asset);
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('引用图片文件不存在或不可读');
        }
        $binary = file_get_contents($path);
        if ($binary === false || $binary === '') {
            throw new RuntimeException('引用图片读取失败');
        }
        $mime = (string)($asset['mime'] ?? 'image/png');
        if (strpos($mime, 'image/') !== 0) {
            $mime = 'image/png';
        }
        return [
            'kind' => 'image',
            'asset_id' => (int)$asset['id'],
            'name' => basename((string)$asset['relative_path']),
            'mime' => $mime,
            'size' => (int)($asset['size_bytes'] ?? strlen($binary)),
            'data_url' => 'data:' . $mime . ';base64,' . base64_encode($binary),
            'url' => $this->assetUrl((int)$asset['id']),
        ];
    }

    private function storeBinary(int $userId, int $conversationId, int $messageId, string $role, string $binary, string $mime, array $options): array {
        $size = strlen($binary);
        if ($size <= 0 || $size > self::MAX_IMAGE_BYTES) {
            throw new InvalidArgumentException('图片大小超出限制');
        }
        $info = @getimagesizefromstring($binary);
        if (is_array($info) && !empty($info['mime'])) {
            $mime = strtolower((string)$info['mime']);
        }
        if (strpos($mime, 'image/') !== 0) {
            throw new InvalidArgumentException('文件不是有效图片');
        }
        $width = is_array($info) ? (int)($info[0] ?? 0) : 0;
        $height = is_array($info) ? (int)($info[1] ?? 0) : 0;
        $ext = $this->extensionForMime($mime, (string)($options['original_name'] ?? ''));
        $now = app_now();
        $token = bin2hex(random_bytes(16));
        $sha = hash('sha256', $binary);
        $stmt = $this->pdo->prepare("INSERT INTO chat_image_assets
            (user_id, conversation_id, message_id, role, source, original_name, mime, ext, size_bytes, width, height, sha256, relative_path, public_token, remote_url, revised_prompt, metadata, created_at, updated_at)
            VALUES (:user_id, :conversation_id, :message_id, :role, :source, :original_name, :mime, :ext, :size_bytes, :width, :height, :sha256, '', :public_token, :remote_url, :revised_prompt, :metadata, :created_at, :updated_at)");
        $stmt->execute([
            ':user_id' => $userId,
            ':conversation_id' => $conversationId,
            ':message_id' => $messageId,
            ':role' => $role,
            ':source' => (string)($options['source'] ?? 'unknown'),
            ':original_name' => $this->cleanName((string)($options['original_name'] ?? 'image.' . $ext)),
            ':mime' => $mime,
            ':ext' => $ext,
            ':size_bytes' => $size,
            ':width' => $width,
            ':height' => $height,
            ':sha256' => $sha,
            ':public_token' => $token,
            ':remote_url' => (string)($options['remote_url'] ?? ''),
            ':revised_prompt' => (string)($options['revised_prompt'] ?? ''),
            ':metadata' => json_encode($options['metadata'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $dir = sprintf('user-%06d/conv-%06d/msg-%06d', $userId, $conversationId, $messageId);
        $filename = sprintf('img-%09d-%02d.%s', $id, max(1, (int)($options['index'] ?? 1)), $ext);
        $relative = $dir . '/' . $filename;
        $absoluteDir = rtrim($this->baseDir, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dir);
        $this->ensureDirectory($absoluteDir, 'Image message storage');
        $absolute = $absoluteDir . DIRECTORY_SEPARATOR . $filename;
        if (file_put_contents($absolute, $binary, LOCK_EX) === false) {
            $this->deleteAssetRow($id);
            throw new RuntimeException('Image file write failed: ' . $absolute);
        }
        $update = $this->pdo->prepare('UPDATE chat_image_assets SET relative_path = :relative_path, updated_at = :updated_at WHERE id = :id');
        $update->execute([':relative_path' => $relative, ':updated_at' => app_now(), ':id' => $id]);
        $asset = $this->findAssetForUser($id, $userId);
        if ($asset === null) {
            throw new RuntimeException('图片资产写入失败');
        }
        return $asset;
    }

    private function deleteAssetRow(int $id): void {
        try {
            $stmt = $this->pdo->prepare('DELETE FROM chat_image_assets WHERE id = :id');
            $stmt->execute([':id' => $id]);
        } catch (Throwable $e) {
        }
    }

    private function ensureDirectory(string $dir, string $label, bool $requireWritable = true): void {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException($label . ' directory could not be created: ' . $dir);
        }
        if ($requireWritable && !is_writable($dir)) {
            throw new RuntimeException($label . ' directory is not writable: ' . $dir);
        }
    }

    private function attachmentFromAsset(array $asset, string $revisedPrompt = ''): array {
        return [
            'kind' => 'image',
            'asset_id' => (int)$asset['id'],
            'name' => basename((string)$asset['relative_path']),
            'mime' => (string)$asset['mime'],
            'size' => (int)$asset['size_bytes'],
            'width' => (int)$asset['width'],
            'height' => (int)$asset['height'],
            'storage' => 'local',
            'url' => $this->assetUrl((int)$asset['id']),
            'revised_prompt' => $revisedPrompt !== '' ? $revisedPrompt : (string)($asset['revised_prompt'] ?? ''),
        ];
    }

    private function download(string $url): array {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('服务器未启用 curl，无法下载远程图片');
        }
        $currentUrl = $url;
        for ($redirects = 0; $redirects <= 3; $redirects++) {
            $target = $this->validatePublicHttpUrl($currentUrl);
            $body = '';
            $location = '';
            $tooLarge = false;
            $ch = curl_init($currentUrl);
            if ($ch === false) {
                throw new RuntimeException('远程图片请求初始化失败');
            }
            $options = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => AppConfig::bool('SSL_VERIFY', true),
                CURLOPT_SSL_VERIFYHOST => AppConfig::bool('SSL_VERIFY', true) ? 2 : 0,
                CURLOPT_USERAGENT => 'sxxk-chat-image-fetcher/1.0',
                CURLOPT_HEADERFUNCTION => function ($ch, string $header) use (&$location): int {
                    $length = strlen($header);
                    $parts = explode(':', $header, 2);
                    if (count($parts) === 2 && strtolower(trim($parts[0])) === 'location') {
                        $location = trim($parts[1]);
                    }
                    return $length;
                },
                CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, &$tooLarge): int {
                    $body .= $chunk;
                    if (strlen($body) > self::MAX_IMAGE_BYTES) {
                        $tooLarge = true;
                        return 0;
                    }
                    return strlen($chunk);
                },
            ];
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            if (!empty($target['resolve'])) {
                $options[CURLOPT_RESOLVE] = [$target['resolve']];
            }
            curl_setopt_array($ch, $options);
            $ok = curl_exec($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $mime = strtolower(trim((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)));
            $err = curl_error($ch);
            curl_close($ch);
            if ($http >= 300 && $http < 400 && $location !== '') {
                if ($redirects >= 3) {
                    throw new RuntimeException('远程图片重定向次数过多');
                }
                $currentUrl = $this->resolveRedirectUrl($currentUrl, $location);
                continue;
            }
            if ($tooLarge) {
                throw new RuntimeException('远程图片过大');
            }
            if ($ok === false || $http < 200 || $http >= 300 || $body === '') {
                throw new RuntimeException('远程图片下载失败：' . ($err ?: ('HTTP ' . $http)));
            }
            if (($pos = strpos($mime, ';')) !== false) {
                $mime = substr($mime, 0, $pos);
            }
            if ($mime === '' || strpos($mime, 'image/') !== 0) {
                $info = @getimagesizefromstring($body);
                $mime = is_array($info) && !empty($info['mime']) ? strtolower((string)$info['mime']) : 'image/png';
            }
            return ['body' => $body, 'mime' => $mime];
        }
        throw new RuntimeException('远程图片下载失败');
    }

    private function validatePublicHttpUrl(string $url): array {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException('远程图片 URL 格式无效');
        }
        $scheme = strtolower((string)$parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('远程图片 URL 不受支持');
        }
        $host = strtolower(trim((string)$parts['host'], '[]'));
        if ($host === '' || $host === 'localhost' || $host === '0.0.0.0' || $host === '::1' || substr($host, -6) === '.local') {
            throw new InvalidArgumentException('不允许下载本机或内网图片地址');
        }
        if (preg_match('/[\x00-\x20]/', $host)) {
            throw new InvalidArgumentException('远程图片 URL 主机无效');
        }
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $resolved = gethostbynamel($host);
            if ($resolved === false || empty($resolved)) {
                throw new InvalidArgumentException('远程图片域名解析失败');
            }
            $ips = $resolved;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new InvalidArgumentException('不允许下载内网、保留或本机图片地址');
            }
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        return [
            'host' => $host,
            'port' => $port,
            'resolve' => filter_var($host, FILTER_VALIDATE_IP) ? '' : ($host . ':' . $port . ':' . $ips[0]),
        ];
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string {
        $location = trim($location);
        if ($location === '' || preg_match('/[\x00-\x1F\x7F]/', $location)) {
            throw new InvalidArgumentException('远程图片重定向地址无效');
        }
        if (preg_match('/^https?:\/\//i', $location)) {
            $this->validatePublicHttpUrl($location);
            return $location;
        }
        $base = parse_url($baseUrl);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
            throw new InvalidArgumentException('远程图片重定向地址无效');
        }
        if (strpos($location, '//') === 0) {
            $target = strtolower((string)$base['scheme']) . ':' . $location;
            $this->validatePublicHttpUrl($target);
            return $target;
        }
        $host = (string)$base['host'];
        if (strpos($host, ':') !== false && $host[0] !== '[') {
            $host = '[' . $host . ']';
        }
        $port = isset($base['port']) ? ':' . (int)$base['port'] : '';
        if ($location[0] === '/') {
            $path = $location;
        } else {
            $basePath = (string)($base['path'] ?? '/');
            $dir = preg_replace('#/[^/]*$#', '/', $basePath) ?: '/';
            $path = $dir . $location;
        }
        $target = strtolower((string)$base['scheme']) . '://' . $host . $port . $path;
        $this->validatePublicHttpUrl($target);
        return $target;
    }

    private function extensionForMime(string $mime, string $name = ''): string {
        $map = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/bmp' => 'bmp',
            'image/svg+xml' => 'svg',
        ];
        if (isset($map[$mime])) {
            return $map[$mime];
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return preg_match('/^[a-z0-9]{2,5}$/', $ext) ? $ext : 'png';
    }

    private function cleanName(string $name): string {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\pL\pN._ -]+/u', '_', $name) ?: 'image.png';
        return mb_substr($name, 0, 200, 'UTF-8');
    }
}
