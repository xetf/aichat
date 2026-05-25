<?php

/**
 * ChatMemoryEmbeddingService
 *
 * 编排：从 ChatEmbeddingClient 取向量 → 写入 ChatMemoryRepository。
 * 调用方都不直接关心 BLOB 序列化、批量分片、错误降级。
 *
 * 典型用法：
 *   $svc = new ChatMemoryEmbeddingService($memoryRepo, $embeddingClient);
 *   $svc->indexBatch($userId, $rowsJustCreated);     // 新建后立即向量化
 *   $svc->rebuildMissing($userId, 100);              // 批量重算
 *
 * 设计：
 *   - 失败永远不抛出（写入流程不被 embedding 拖垮）；返回 success/failed 计数
 *   - 一次最多发 32 条到模型，避免 payload / token 超限
 *   - 自动跳过没有 content 的项目
 */
class ChatMemoryEmbeddingService
{
    public const BATCH_SIZE = 32;

    private ChatMemoryRepository $repo;
    private ChatEmbeddingClient $client;

    public function __construct(ChatMemoryRepository $repo, ChatEmbeddingClient $client)
    {
        $this->repo = $repo;
        $this->client = $client;
    }

    /**
     * 给一组刚建好的记忆 rows 写入 embedding。
     * @param array $rows 每项必须有 id（int）和 content（string）
     * @return array{success:int, failed:int, model:string, dim:int, errors:string[]}
     */
    public function indexBatch(int $userId, array $rows): array
    {
        $valid = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $id = (int)($row['id'] ?? 0);
            $content = trim((string)($row['content'] ?? ''));
            if ($id <= 0 || $content === '') continue;
            $valid[] = ['id' => $id, 'content' => $content];
        }
        if (empty($valid)) {
            return ['success' => 0, 'failed' => 0, 'model' => $this->client->getModel(), 'dim' => 0, 'errors' => []];
        }

        $success = 0;
        $failed = 0;
        $errors = [];
        $dim = 0;
        $model = $this->client->getModel();

        foreach (array_chunk($valid, self::BATCH_SIZE) as $chunk) {
            $texts = array_map(static fn($r) => $r['content'], $chunk);
            $resp = $this->client->embed($texts);
            if (($resp['status'] ?? '') !== 'success') {
                $failed += count($chunk);
                $msg = (string)($resp['message'] ?? '未知错误');
                $errors[] = $msg;
                AppLogger::warning('CHAT_MEMORY_EMBED_FAILED', ['message' => $msg, 'user_id' => $userId, 'count' => count($chunk)]);
                continue;
            }
            $vectors = $resp['vectors'] ?? [];
            $dim = (int)($resp['dim'] ?? ($vectors[0] ? count($vectors[0]) : 0));
            foreach ($chunk as $i => $row) {
                if (!isset($vectors[$i]) || !is_array($vectors[$i])) {
                    $failed++;
                    continue;
                }
                $bytes = ChatEmbeddingClient::pack($vectors[$i]);
                if ($bytes === '') {
                    $failed++;
                    continue;
                }
                if ($this->repo->saveEmbedding((int)$row['id'], $userId, $bytes, $model, $dim)) {
                    $success++;
                } else {
                    $failed++;
                }
            }
        }

        return [
            'success' => $success,
            'failed' => $failed,
            'model' => $model,
            'dim' => $dim,
            'errors' => array_slice($errors, 0, 5),
        ];
    }

    /**
     * 批量重算用户所有缺失 / 失效的 embedding。一次跑最多 maxItems 条；前端可重复调用。
     */
    public function rebuildMissing(int $userId, int $maxItems = 100): array
    {
        $maxItems = max(1, min(500, $maxItems));
        $rows = $this->repo->listMissingEmbedding($userId, $this->client->getModel(), $maxItems);
        $remaining = $this->repo->countMissingEmbedding($userId, $this->client->getModel()) - count($rows);
        $result = $this->indexBatch($userId, $rows);
        $result['picked'] = count($rows);
        $result['remaining_after'] = max(0, $remaining + ($result['failed'] ?? 0));
        return $result;
    }

    /**
     * 给一段 query 文本算向量。失败返回 null。
     * @return float[]|null
     */
    public function embedQuery(string $text): ?array
    {
        $r = $this->client->embedOne($text);
        if (($r['status'] ?? '') !== 'success' || empty($r['vector'])) {
            return null;
        }
        return $r['vector'];
    }
}
