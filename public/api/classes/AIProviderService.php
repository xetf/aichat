<?php
/**
 * @file AIProviderService.php
 * @brief AI 提供商配置服务 — 数据库读写、连通性测试
 * @author Marx-Nexus Team
 * @version 1.0.0
 */

class AIProviderService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /** 列出所有提供商（密钥脱敏） */
    public function listAll(): array
    {
        $stmt = $this->pdo->query("SELECT * FROM ai_providers ORDER BY is_default DESC, id ASC");
        $list = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($list as &$p) {
            $key = $p['api_key'];
            $p['api_key_masked'] = empty($key) ? '' : (strlen($key) > 8
                ? substr($key, 0, 4) . '****' . substr($key, -4) : '****');
            unset($p['api_key']);
        }
        return $list;
    }

    /** 保存（新增或更新）。更新时若 api_key 为空则沿用旧值。 */
    public function save(array $input, string $mode): void
    {
        $id      = isset($input['id']) ? (int)$input['id'] : 0;
        $name    = trim($input['name'] ?? '');
        $type    = trim($input['provider_type'] ?? 'openai_compatible');
        $url     = trim($input['base_url'] ?? '');
        $apiKey  = trim($input['api_key'] ?? '');
        $model   = trim($input['model'] ?? '');
        $extra   = trim($input['extra_params'] ?? '{}');
        $headers = trim($input['extra_headers'] ?? '{}');
        $active  = isset($input['is_active']) ? (int)$input['is_active'] : 1;
        $isDef   = isset($input['is_default']) ? (int)$input['is_default'] : 0;
        // 推理强度：'' = 未设置；'none' = 非推理模型；其他值 = 具体档位（透传到 reasoning_effort 字段）
        $reasoningEffort = isset($input['reasoning_effort']) ? trim((string)$input['reasoning_effort']) : '';

        if ($name === '' || $url === '') {
            throw new InvalidArgumentException('名称和接口地址为必填项');
        }
        if (json_decode($extra) === null && $extra !== '{}') {
            throw new InvalidArgumentException('extra_params 不是合法 JSON');
        }
        if (json_decode($headers) === null && $headers !== '{}') {
            throw new InvalidArgumentException('extra_headers 不是合法 JSON');
        }

        // 保守规范化 URL（仅在明确缺端点时补全；DeepSeek 等异类保持原样）
        if (!class_exists('LlmUrlResolver')) {
            require_once __DIR__ . '/LlmUrlResolver.php';
        }
        $url = LlmUrlResolver::normalize($url);

        // 更新时若 api_key 为空，沿用旧值（避免设默认等操作清空密钥）
        if ($mode === 'update' && $apiKey === '') {
            $old = $this->pdo->prepare("SELECT api_key FROM ai_providers WHERE id=:id");
            $old->execute([':id' => $id]);
            $oldRow = $old->fetch(PDO::FETCH_ASSOC);
            if ($oldRow) {
                $apiKey = $oldRow['api_key'];
            }
        }

        if ($mode === 'create') {
            $stmt = $this->pdo->prepare("
                INSERT INTO ai_providers (name, provider_type, base_url, api_key, model, extra_params, extra_headers, is_default, is_active, reasoning_effort)
                VALUES (:n, :t, :u, :k, :m, :e, :h, :d, :a, :re)
            ");
        } else {
            $stmt = $this->pdo->prepare("
                UPDATE ai_providers SET
                    name=:n, provider_type=:t, base_url=:u, api_key=:k, model=:m,
                    extra_params=:e, extra_headers=:h, is_default=:d, is_active=:a,
                    reasoning_effort=:re, updated_at=:now
                WHERE id=:id
            ");
            $stmt->bindValue(':now', app_now());
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        }

        $stmt->bindValue(':n', $name);
        $stmt->bindValue(':t', $type);
        $stmt->bindValue(':u', $url);
        $stmt->bindValue(':k', $apiKey);
        $stmt->bindValue(':m', $model);
        $stmt->bindValue(':e', $extra);
        $stmt->bindValue(':h', $headers);
        $stmt->bindValue(':d', $isDef, PDO::PARAM_INT);
        $stmt->bindValue(':a', $active, PDO::PARAM_INT);
        $stmt->bindValue(':re', $reasoningEffort);
        $stmt->execute();

        if ($isDef) {
            $targetId = $mode === 'create' ? $this->pdo->lastInsertId() : $id;
            $this->pdo->prepare("UPDATE ai_providers SET is_default=0 WHERE id != :id")
                ->execute([':id' => $targetId]);
        }
    }

    /** 设为默认提供商 */
    public function setDefault(int $id): void
    {
        $stmt = $this->pdo->prepare("SELECT id FROM ai_providers WHERE id = :id");
        $stmt->execute([':id' => $id]);
        if (!$stmt->fetch()) {
            throw new InvalidArgumentException('提供商不存在');
        }
        $this->pdo->exec("UPDATE ai_providers SET is_default=0");
        $this->pdo->prepare("UPDATE ai_providers SET is_default=1, updated_at=:now WHERE id=:id")
            ->execute([':id' => $id, ':now' => app_now()]);
    }

    /** 删除提供商 */
    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare("SELECT is_default FROM ai_providers WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('提供商不存在');
        }
        if ($row['is_default']) {
            $count = (int)$this->pdo->query("SELECT COUNT(*) FROM ai_providers")->fetchColumn();
            if ($count <= 1) {
                throw new InvalidArgumentException('不能删除唯一的提供商');
            }
        }
        $this->pdo->prepare("DELETE FROM ai_providers WHERE id = :id")->execute([':id' => $id]);
    }

    /**
     * 连通性测试：自动尝试多个候选 URL，返回首个成功的；全部失败时返回最有信息量的错误。
     *
     * 返回字段：
     *   connectivity   bool       是否成功
     *   http_code      int        最后一次/成功那次的 HTTP code
     *   message        string     友好提示
     *   tested_url     string     实际成功（或最后失败）那次用的 URL
     *   suggested_url  string|null 若与用户输入不同（自动探测发现的工作 URL），UI 可一键应用
     *   tried          array      所有试过的 URL 清单（仅在失败时给出，方便排查）
     */
    public function testConnectivity(array $input): array
    {
        // 如果提供了 id，从 DB 装载完整配置
        if (!empty($input['id'])) {
            $stmt = $this->pdo->prepare("SELECT * FROM ai_providers WHERE id = :id");
            $stmt->execute([':id' => (int)$input['id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['connectivity' => false, 'http_code' => 0, 'message' => '提供商不存在'];
            }
            $url     = $row['base_url'];
            $apiKey  = $row['api_key'];
            $model   = $row['model'];
            $extra   = $row['extra_params'];
            $headers = $row['extra_headers'];
        } else {
            $url     = trim($input['base_url'] ?? '');
            $apiKey  = trim($input['api_key'] ?? '');
            $model   = trim($input['model'] ?? 'deepseek-v4-flash');
            $extra   = trim($input['extra_params'] ?? '{}');
            $headers = trim($input['extra_headers'] ?? '{}');
        }

        if ($url === '') {
            return ['connectivity' => false, 'http_code' => 0, 'message' => '接口地址不能为空'];
        }

        if (!class_exists('LlmUrlResolver')) {
            require_once __DIR__ . '/LlmUrlResolver.php';
        }

        $extraArr        = json_decode($extra, true) ?: [];
        $extraHeadersArr = json_decode($headers, true) ?: [];
        $candidates      = LlmUrlResolver::candidates($url);

        $tried   = [];
        $bestErr = null; // 在所有候选都失败时择优返回

        foreach ($candidates as $candidate) {
            $tried[] = $candidate;
            $r = $this->probeOnce($candidate, $apiKey, $model, $extraArr, $extraHeadersArr);
            $r['tested_url'] = $candidate;

            // 成功
            if (!empty($r['connectivity'])) {
                $r['suggested_url'] = ($candidate !== $url) ? $candidate : null;
                if ($r['suggested_url']) {
                    $r['message'] .= '（实际工作 URL: ' . $candidate . '，建议保存为该值）';
                }
                $r['tried'] = $tried;
                return $r;
            }

            // 鉴权错误：是 API 真在这里、密钥不对，直接返回，不必再试别的候选
            if (in_array((int)($r['http_code'] ?? 0), [401, 403], true)) {
                $r['tried'] = $tried;
                return $r;
            }

            // 记录"最有信息量"的失败（优先级：HTTP 4xx/5xx 业务错误 > HTML 网页 > 网络错误）
            $bestErr = self::pickBetterError($bestErr, $r);
        }

        // 所有候选都失败：返回最有信息量的那个，并列出试过的 URL
        $bestErr           = $bestErr ?: ['connectivity' => false, 'http_code' => 0, 'message' => '未知错误'];
        $bestErr['tried']  = $tried;
        if (!isset($bestErr['tested_url'])) {
            $bestErr['tested_url'] = end($candidates) ?: $url;
        }
        // 在 message 后追加候选清单，方便用户一眼看出已自动尝试过哪些
        if (count($tried) > 1) {
            $bestErr['message'] .= ' [已自动尝试: ' . implode('，', $tried) . ']';
        }
        return $bestErr;
    }

    /**
     * 单次探测：发一个最小请求，区分"成功 / 鉴权失败 / HTML 网页 / 业务错误 / 网络错误"。
     */
    private function probeOnce(
        string $url,
        string $apiKey,
        string $model,
        array $extraParams,
        array $extraHeaders
    ): array {
        $isResponses = (bool) preg_match('#/responses/?$#i', (string)(parse_url($url, PHP_URL_PATH) ?: ''));
        if ($isResponses) {
            if (array_key_exists('max_tokens', $extraParams) && !array_key_exists('max_output_tokens', $extraParams)) {
                $extraParams['max_output_tokens'] = $extraParams['max_tokens'];
                unset($extraParams['max_tokens']);
            }
            $body = array_merge([
                'model' => $model,
                'input' => [['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'hi']]]],
                'instructions' => "Follow the user's instructions.",
                'stream' => false,
                'max_output_tokens' => 100,
            ], $extraParams);
        } else {
            $body = array_merge([
                'model'      => $model,
                'messages'   => [['role' => 'user', 'content' => 'hi']],
                'stream'     => false,
                'max_tokens' => 100,
            ], $extraParams);
            if (self::isOpenRouterUrl($url) && array_key_exists('reasoning_effort', $body)) {
                $effort = strtolower(trim((string)$body['reasoning_effort']));
                unset($body['reasoning_effort']);
                if ($effort !== '' && $effort !== 'none' && !isset($body['reasoning'])) {
                    $body['reasoning'] = ['effort' => self::normalizeOpenRouterReasoningEffort($effort)];
                }
            }
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['connectivity' => false, 'http_code' => 0, 'message' => 'cURL 初始化失败'];
        }

        $httpHeaders = ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'];
        foreach ($extraHeaders as $hk => $hv) {
            if ((string)$hv !== '') {
                $httpHeaders[] = $hk . ': ' . $hv;
            }
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER     => $httpHeaders,
            CURLOPT_SSL_VERIFYPEER => AppConfig::bool('SSL_VERIFY', true),
            CURLOPT_SSL_VERIFYHOST => AppConfig::bool('SSL_VERIFY', true) ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
        ]);

        $response  = curl_exec($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $curlError = curl_error($ch);
        $curlErrno = curl_errno($ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }

        if ($curlError || $response === false) {
            return ['connectivity' => false, 'http_code' => 0, 'message' => '网络连接失败：' . ($curlError ?: 'errno=' . $curlErrno)];
        }

        // 鉴权失败
        if ($httpCode === 401 || $httpCode === 403) {
            return ['connectivity' => false, 'http_code' => $httpCode, 'message' => '鉴权失败 (HTTP ' . $httpCode . ')，请检查 API Key'];
        }

        $respData  = json_decode($response, true);
        $content   = $isResponses ? self::extractResponsesContent(is_array($respData) ? $respData : []) : ($respData['choices'][0]['message']['content']   ?? null);
        $reasoning = $respData['choices'][0]['message']['reasoning'] ?? null;

        // 成功（含 reasoning 兜底提示）
        if ($httpCode === 200 && $content !== null && $content !== '') {
            return ['connectivity' => true, 'http_code' => $httpCode, 'message' => '连接成功，模型正常响应'];
        }
        if ($httpCode === 200 && $reasoning !== null) {
            return [
                'connectivity' => true,
                'http_code'    => $httpCode,
                'message'      => '连接成功，但模型返回了推理内容（reasoning）而非实际响应。建议在 extra_params 里禁用推理/思考模式，或调大 max_tokens',
            ];
        }

        // HTTP 200 但不是 JSON：很可能 URL 指向网页（中转站首页），明确诊断
        if ($httpCode === 200) {
            if (self::looksLikeHtml($contentType, (string)$response)) {
                return [
                    'connectivity' => false,
                    'http_code'    => $httpCode,
                    'message'      => 'URL 指向的是网页而非 API（返回 HTML），路径不正确',
                    'is_html'      => true,
                ];
            }
            $raw = substr((string)$response, 0, 300);
            return ['connectivity' => false, 'http_code' => $httpCode, 'message' => '响应格式异常（HTTP 200 但无有效 content）。原始返回: ' . $raw];
        }

        // 其他 HTTP 错误：尽量提取 error.message
        $detail = isset($respData['error']['message'])
            ? $respData['error']['message']
            : substr((string)$response, 0, 300);
        return ['connectivity' => false, 'http_code' => $httpCode, 'message' => '请求失败 (HTTP ' . $httpCode . '): ' . $detail];
    }

    /** 在多个失败结果中挑信息量最大的：HTTP 4xx/5xx 业务错误 > HTML 网页 > 网络错误/0。 */
    private static function pickBetterError(?array $cur, array $next): array
    {
        if ($cur === null) return $next;
        $score = function (array $r): int {
            $code = (int)($r['http_code'] ?? 0);
            // HTTP 业务错误（非 200）信息量最大
            if ($code >= 400 && $code < 600 && $code !== 401 && $code !== 403) return 3;
            // HTML（200 + html）次之
            if (!empty($r['is_html'])) return 2;
            // 200 但其他格式问题
            if ($code === 200) return 1;
            // 网络错误或 0
            return 0;
        };
        return $score($next) > $score($cur) ? $next : $cur;
    }

    private static function looksLikeHtml(string $contentType, string $body): bool
    {
        if (stripos($contentType, 'text/html') !== false) return true;
        $head = ltrim(substr($body, 0, 200));
        if ($head === '') return false;
        return (bool) preg_match('#^<!doctype\s+html|^<html[\s>]|^<head[\s>]#i', $head);
    }

    private static function extractResponsesContent(array $data): ?string
    {
        if (isset($data['output_text']) && is_string($data['output_text']) && $data['output_text'] !== '') {
            return $data['output_text'];
        }
        $output = $data['output'] ?? [];
        if (!is_array($output)) {
            return null;
        }
        $chunks = [];
        foreach ($output as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = strtolower((string)($item['type'] ?? ''));
            if (strpos($type, 'reasoning') !== false || strpos($type, 'thinking') !== false || strpos($type, 'thought') !== false) {
                continue;
            }
            if (isset($item['content']) && is_array($item['content'])) {
                foreach ($item['content'] as $part) {
                    if (is_array($part) && isset($part['text']) && (string)$part['text'] !== '') {
                        $chunks[] = (string)$part['text'];
                    }
                }
            } elseif (isset($item['text']) && (string)$item['text'] !== '') {
                $chunks[] = (string)$item['text'];
            }
        }
        $text = implode('', $chunks);
        return $text !== '' ? $text : null;
    }

    private static function isOpenRouterUrl(string $url): bool
    {
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
        return $host === 'openrouter.ai' || $host === 'api.openrouter.ai' || substr($host, -14) === '.openrouter.ai';
    }

    private static function normalizeOpenRouterReasoningEffort(string $effort): string
    {
        if ($effort === 'max' || $effort === 'x-high' || $effort === 'extra_high') {
            return 'xhigh';
        }
        return $effort;
    }
}
