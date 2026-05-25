<?php

class ChatMemoryV2EmbeddingService {
    public const BATCH_SIZE = 32;

    private ChatMemoryV2Store $store;
    private ChatEmbeddingClient $client;

    public function __construct(ChatMemoryV2Store $store, ChatEmbeddingClient $client) {
        $this->store = $store;
        $this->client = $client;
    }

    public function indexBatch(int $userId, array $rows): array {
        $valid = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int)($row['id'] ?? 0);
            $content = trim((string)($row['content'] ?? ''));
            if ($id > 0 && $content !== '') {
                $valid[] = ['id' => $id, 'content' => $content];
            }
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
            $texts = array_map(static fn(array $row): string => $row['content'], $chunk);
            $resp = $this->client->embed($texts);
            if (($resp['status'] ?? '') !== 'success') {
                $failed += count($chunk);
                $message = (string)($resp['message'] ?? 'embedding failed');
                $errors[] = $message;
                AppLogger::warning('CHAT_MEMORY_V2_EMBED_FAILED', ['message' => $message, 'user_id' => $userId, 'count' => count($chunk)]);
                continue;
            }
            $vectors = is_array($resp['vectors'] ?? null) ? $resp['vectors'] : [];
            $dim = (int)($resp['dim'] ?? (isset($vectors[0]) && is_array($vectors[0]) ? count($vectors[0]) : 0));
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
                if ($this->store->saveEmbedding((int)$row['id'], $userId, $bytes, $model, $dim, (string)$row['content'])) {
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

    public function rebuildMissing(int $userId, int $maxItems = 100): array {
        $maxItems = max(1, min(500, $maxItems));
        $rows = $this->store->listMissingEmbedding($userId, $this->client->getModel(), $maxItems);
        $remaining = $this->store->countMissingEmbedding($userId, $this->client->getModel()) - count($rows);
        $result = $this->indexBatch($userId, $rows);
        $result['picked'] = count($rows);
        $result['remaining_after'] = max(0, $remaining + (int)($result['failed'] ?? 0));
        return $result;
    }
}
