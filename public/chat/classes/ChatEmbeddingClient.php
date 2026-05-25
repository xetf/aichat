<?php

require_once __DIR__ . '/ChatProviderEndpointResolver.php';

/**
 * ChatEmbeddingClient
 *
 * 向 OpenAI 兼容 `/embeddings` 端点请求向量化结果。
 *
 * 期望 provider 形如 ChatSettingsRepository::getEmbeddingRuntimeProvider() 返回的：
 *   - api_key
 *   - base_url           （chat 用的 URL；自动推断 embedding 端点）
 *   - extra_headers
 *   - capabilities.embedding.model  （embedding 模型 ID；可选独立于 chat model）
 *   - capabilities.embedding.url    （可选；显式指定 embedding 端点）
 *   - model                         （capabilities.embedding.model 缺失时退回此）
 *
 * 调用：
 *   $r = $client->embed(['hello world', 'foo bar']);
 *   if ($r['status'] === 'success') { $vec0 = $r['vectors'][0]; }
 *
 * 单条向量化：embedOne($text); 返回 ['status', 'vector', 'dim', 'model']。
 *
 * 序列化为 SQLite BLOB：用 self::pack($vec) 转 float32 二进制；self::unpack($bytes) 还原。
 */
class ChatEmbeddingClient
{
    private array $provider;
    private string $endpoint;
    private string $model;

    public function __construct(array $provider)
    {
        $this->provider = $provider;
        $caps = is_array($provider['capabilities'] ?? null) ? $provider['capabilities'] : [];
        $embedCfg = is_array($caps['embedding'] ?? null) ? $caps['embedding'] : [];
        $this->model = trim((string)($embedCfg['model'] ?? '')) !== ''
            ? trim((string)$embedCfg['model'])
            : trim((string)($provider['model'] ?? ''));
        $explicitUrl = trim((string)($embedCfg['url'] ?? ''));
        $this->endpoint = $explicitUrl !== ''
            ? $explicitUrl
            : self::resolveEndpoint((string)($provider['vendor_base_url'] ?? $provider['base_url'] ?? ''), (string)($provider['endpoint_path'] ?? ''));
    }

    public function getModel(): string { return $this->model; }
    public function getEndpoint(): string { return $this->endpoint; }

    /**
     * 把任意 chat base_url 推断成 embedding 端点。
     * 1. 包含 /chat/completions  → 替换成 /embeddings
     * 2. 包含 /chat              → 替换成 /embeddings
     * 3. 末尾追加 /embeddings（去掉重复斜杠）
     */
    public static function resolveEndpoint(string $baseUrl, string $endpointPath = ''): string
    {
        if (trim($endpointPath) !== '') {
            return ChatProviderEndpointResolver::join($baseUrl, $endpointPath);
        }
        $url = trim($baseUrl);
        if ($url === '') return '';
        if (strpos($url, '/chat/completions') !== false) {
            return str_replace('/chat/completions', '/embeddings', $url);
        }
        if (strpos($url, '/chat') !== false) {
            return preg_replace('#/chat(?=/|$)#', '/embeddings', $url, 1) ?? $url;
        }
        $url = rtrim($url, '/');
        return $url . '/embeddings';
    }

    /**
     * 批量向量化一组文本，返回 vectors（与输入同序）。
     *
     * @param string[] $texts
     * @return array{status:string, vectors?:array<int, float[]>, dim?:int, model?:string, message?:string}
     */
    public function embed(array $texts): array
    {
        $cleaned = [];
        foreach ($texts as $t) {
            $s = trim((string)$t);
            if ($s !== '') $cleaned[] = $s;
        }
        if (empty($cleaned)) {
            return ['status' => 'error', 'message' => '没有可向量化的文本'];
        }
        if (trim((string)($this->provider['api_key'] ?? '')) === '') {
            return ['status' => 'error', 'message' => 'embedding provider 未配置 API Key'];
        }
        if ($this->endpoint === '') {
            return ['status' => 'error', 'message' => '无法解析 embedding 端点'];
        }
        if ($this->model === '') {
            return ['status' => 'error', 'message' => 'embedding 模型未配置'];
        }

        $body = json_encode([
            'model' => $this->model,
            'input' => count($cleaned) === 1 ? $cleaned[0] : $cleaned,
        ], JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            return ['status' => 'error', 'message' => 'embedding 请求体编码失败'];
        }

        $extraHeaders = [];
        foreach (($this->provider['extra_headers'] ?? []) as $key => $value) {
            if ((string)$value !== '') {
                $extraHeaders[] = $key . ': ' . $value;
            }
        }
        $headers = array_merge([
            'Authorization: Bearer ' . $this->provider['api_key'],
            'Content-Type: application/json',
            'Accept: application/json',
        ], $extraHeaders);

        $ch = curl_init($this->endpoint);
        if ($ch === false) {
            return ['status' => 'error', 'message' => 'cURL 初始化失败'];
        }
        $sslVerify = AppConfig::bool('SSL_VERIFY', true);
        // embedding 调用一般 < 2s；批量多条最多放宽到 60s
        $timeout = max(15, min(120, count($cleaned) * 2 + 10));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $sslVerify,
            CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($curlError || $response === false) {
            return ['status' => 'error', 'message' => '网络连接失败：' . ($curlError ?: 'cURL 执行失败')];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            $snippet = function_exists('mb_substr') ? mb_substr((string)$response, 0, 500, 'UTF-8') : substr((string)$response, 0, 500);
            return ['status' => 'error', 'message' => 'embedding HTTP ' . $httpCode . '：' . $snippet];
        }
        $data = json_decode((string)$response, true);
        if (!is_array($data)) {
            return ['status' => 'error', 'message' => 'embedding 响应 JSON 解析失败'];
        }
        if (isset($data['error'])) {
            $msg = is_array($data['error']) ? ($data['error']['message'] ?? json_encode($data['error'], JSON_UNESCAPED_UNICODE)) : (string)$data['error'];
            return ['status' => 'error', 'message' => 'embedding API 错误：' . $msg];
        }
        if (!isset($data['data']) || !is_array($data['data'])) {
            return ['status' => 'error', 'message' => 'embedding 响应缺少 data 字段'];
        }

        $vectors = [];
        foreach ($data['data'] as $row) {
            if (!is_array($row) || !isset($row['embedding']) || !is_array($row['embedding'])) {
                continue;
            }
            $vec = [];
            foreach ($row['embedding'] as $v) {
                $vec[] = (float)$v;
            }
            $vectors[] = $vec;
        }
        if (count($vectors) !== count($cleaned)) {
            // 部分模型在多输入时会丢条；保守处理：返回错误，让调用方降级
            return ['status' => 'error', 'message' => 'embedding 返回向量数与输入数不一致'];
        }
        return [
            'status' => 'success',
            'vectors' => $vectors,
            'dim' => count($vectors[0]),
            'model' => $this->model,
        ];
    }

    /** 单条便捷接口 */
    public function embedOne(string $text): array
    {
        $r = $this->embed([$text]);
        if (($r['status'] ?? '') !== 'success' || empty($r['vectors'])) {
            return ['status' => 'error', 'message' => $r['message'] ?? 'embedding 失败'];
        }
        return [
            'status' => 'success',
            'vector' => $r['vectors'][0],
            'dim' => $r['dim'] ?? count($r['vectors'][0]),
            'model' => $r['model'] ?? $this->model,
        ];
    }

    /** float[] → little-endian float32 二进制（用作 SQLite BLOB） */
    public static function pack(array $vector): string
    {
        if (empty($vector)) return '';
        return pack('g*', ...$vector);
    }

    /** little-endian float32 二进制 → float[] */
    public static function unpack(string $bytes): array
    {
        if ($bytes === '') return [];
        $arr = unpack('g*', $bytes);
        return $arr === false ? [] : array_values($arr);
    }

    /** 余弦相似度。两向量长度不一致返回 -1。 */
    public static function cosine(array $a, array $b): float
    {
        $n = count($a);
        if ($n === 0 || $n !== count($b)) return -1.0;
        $dot = 0.0; $na = 0.0; $nb = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $av = (float)$a[$i]; $bv = (float)$b[$i];
            $dot += $av * $bv;
            $na += $av * $av;
            $nb += $bv * $bv;
        }
        if ($na <= 0 || $nb <= 0) return -1.0;
        return $dot / sqrt($na * $nb);
    }
}
