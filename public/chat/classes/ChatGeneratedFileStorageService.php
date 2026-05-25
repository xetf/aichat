<?php

class ChatGeneratedFileStorageService {
    private const MAX_FILE_BYTES = 5242880;

    private ChatGeneratedFileRepository $repo;
    private string $baseDir;

    public function __construct(ChatGeneratedFileRepository $repo, ?string $baseDir = null) {
        $this->repo = $repo;
        $this->baseDir = $baseDir ?: APP_PRIVATE_ROOT . '/data/chat-generated';
        if (!is_dir($this->baseDir)) {
            mkdir($this->baseDir, 0755, true);
        }
    }

    public function storeTextFile(int $userId, int $conversationId, int $messageId, string $type, string $filename, string $content, array $metadata = []): array {
        $type = strtolower(trim($type));
        $ext = $this->extensionForType($type);
        $mime = $this->mimeForType($type);
        $filename = $this->normalizeFilename($filename, $ext);
        if ($type === 'html') {
            $content = $this->normalizeHtml($content, $filename);
        }
        $bytes = strlen($content);
        if ($bytes <= 0) {
            throw new InvalidArgumentException('文件内容为空');
        }
        if ($bytes > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException('文件内容过大');
        }
        $row = $this->repo->create([
            'user_id' => $userId,
            'conversation_id' => $conversationId,
            'message_id' => $messageId,
            'file_name' => $filename,
            'mime_type' => $mime,
            'visibility' => 'private',
            'metadata' => array_merge($metadata, ['file_type' => $type]),
        ]);
        $id = (int)($row['id'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('生成文件记录创建失败');
        }
        $dir = sprintf('user-%06d/conv-%06d/msg-%06d', $userId, $conversationId, $messageId);
        $safeDiskName = sprintf('file-%09d-%s.%s', $id, bin2hex(random_bytes(4)), $ext);
        $relative = $dir . '/' . $safeDiskName;
        $absoluteDir = rtrim($this->baseDir, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dir);
        if (!is_dir($absoluteDir)) {
            mkdir($absoluteDir, 0755, true);
        }
        $absolute = $absoluteDir . DIRECTORY_SEPARATOR . $safeDiskName;
        if (file_put_contents($absolute, $content, LOCK_EX) === false) {
            $this->repo->softDelete($id);
            throw new RuntimeException('生成文件写入磁盘失败');
        }
        $checksum = hash_file('sha256', $absolute) ?: '';
        $updated = $this->repo->updateStorage($id, $userId, $relative, $this->fileUrl($id), (int)filesize($absolute), $checksum);
        if ($updated === null) {
            throw new RuntimeException('生成文件记录更新失败');
        }
        return $this->publicFile($updated);
    }

    public function findForUser(int $id, int $userId): ?array {
        return $this->repo->findForUser($id, $userId);
    }

    public function absolutePath(array $file): string {
        $relative = ltrim(str_replace(['\\', '..'], ['/', ''], (string)($file['file_path'] ?? '')), '/');
        $base = realpath($this->baseDir);
        if ($base === false) {
            throw new RuntimeException('文件存储目录不存在');
        }
        $path = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $real = realpath($path);
        if ($real !== false && $real !== $base && strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
            throw new RuntimeException('文件路径无效');
        }
        return $real !== false ? $real : $path;
    }

    public function publicFile(array $file): array {
        $metadata = is_array($file['metadata'] ?? null) ? $file['metadata'] : [];
        return [
            'id' => (int)($file['id'] ?? 0),
            'name' => (string)($file['file_name'] ?? ''),
            'url' => (string)($file['file_url'] ?? $this->fileUrl((int)($file['id'] ?? 0))),
            'mime' => (string)($file['mime_type'] ?? ''),
            'size' => (int)($file['size_bytes'] ?? 0),
            'type' => (string)($metadata['file_type'] ?? ''),
            'created_at' => (string)($file['created_at'] ?? ''),
        ];
    }

    public function fileUrl(int $id): string {
        return '/chat/api/file.php?id=' . rawurlencode((string)$id);
    }

    private function extensionForType(string $type): string {
        if ($type === 'txt') {
            return 'txt';
        }
        if ($type === 'md' || $type === 'markdown') {
            return 'md';
        }
        if ($type === 'html') {
            return 'html';
        }
        if ($type === 'docx') {
            return 'docx';
        }
        if ($type === 'xlsx') {
            return 'xlsx';
        }
        if ($type === 'pptx') {
            return 'pptx';
        }
        throw new InvalidArgumentException('暂不支持的文件类型');
    }

    private function mimeForType(string $type): string {
        if ($type === 'txt') {
            return 'text/plain; charset=utf-8';
        }
        if ($type === 'md' || $type === 'markdown') {
            return 'text/markdown; charset=utf-8';
        }
        if ($type === 'html') {
            return 'text/html; charset=utf-8';
        }
        if ($type === 'docx') {
            return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        }
        if ($type === 'xlsx') {
            return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }
        if ($type === 'pptx') {
            return 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
        }
        return 'application/octet-stream';
    }

    private function normalizeFilename(string $filename, string $ext): string {
        $filename = trim($filename);
        if ($filename === '') {
            $filename = 'generated-' . date('Ymd-His') . '.' . $ext;
        }
        $filename = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|'], '-', $filename);
        $filename = preg_replace('/\s+/u', ' ', $filename) ?? $filename;
        $filename = trim($filename, " .\t\n\r\0\x0B");
        if ($filename === '') {
            $filename = 'generated-' . date('Ymd-His') . '.' . $ext;
        }
        if (!preg_match('/\.' . preg_quote($ext, '/') . '$/i', $filename)) {
            $filename .= '.' . $ext;
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr') && mb_strlen($filename, 'UTF-8') > 120) {
            $suffix = '.' . $ext;
            $filename = rtrim(mb_substr($filename, 0, 120 - mb_strlen($suffix, 'UTF-8'), 'UTF-8'), " .") . $suffix;
        } elseif (!function_exists('mb_strlen') && strlen($filename) > 180) {
            $filename = substr($filename, 0, 180 - strlen($ext) - 1) . '.' . $ext;
        }
        return $filename;
    }

    private function normalizeHtml(string $content, string $filename): string {
        $trimmed = trim($content);
        if (preg_match('/<!doctype\s+html|<html[\s>]/i', $trimmed)) {
            return $trimmed;
        }
        $title = htmlspecialchars(pathinfo($filename, PATHINFO_FILENAME), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return "<!doctype html>\n<html lang=\"zh-CN\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<title>" . $title . "</title>\n<style>body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;line-height:1.75;max-width:900px;margin:40px auto;padding:0 24px;color:#111827;background:#fff;}pre,code{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;}pre{background:#f6f8fa;padding:16px;border-radius:12px;overflow:auto;}table{border-collapse:collapse;width:100%;}td,th{border:1px solid #e5e7eb;padding:8px;}img{max-width:100%;height:auto;}</style>\n</head>\n<body>\n" . $trimmed . "\n</body>\n</html>\n";
    }
}
