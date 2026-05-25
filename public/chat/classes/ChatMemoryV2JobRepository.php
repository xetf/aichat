<?php

class ChatMemoryV2JobRepository {
    private PDO $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    public function create(string $jobType, array $payload = []): array {
        $now = app_now();
        $stmt = $this->pdo->prepare("INSERT INTO memory_jobs
            (job_type, status, payload, result, error_message, started_at, finished_at, created_at, updated_at)
            VALUES (:job_type, 'pending', :payload, '{}', '', NULL, NULL, :created_at, :updated_at)");
        $stmt->execute([
            ':job_type' => trim($jobType) !== '' ? trim($jobType) : 'unknown',
            ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        return $this->find((int)$this->pdo->lastInsertId()) ?: [];
    }

    public function find(int $id): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM memory_jobs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function latestByType(string $jobType): ?array {
        $stmt = $this->pdo->prepare('SELECT * FROM memory_jobs WHERE job_type = :job_type ORDER BY id DESC LIMIT 1');
        $stmt->execute([':job_type' => trim($jobType)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->hydrate($row) : null;
    }

    public function listByType(string $jobType, int $limit = 20): array {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->prepare("SELECT * FROM memory_jobs WHERE job_type = :job_type ORDER BY id DESC LIMIT {$limit}");
        $stmt->execute([':job_type' => trim($jobType)]);
        return array_map([$this, 'hydrate'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function updateStatus(int $id, string $status, array $result = [], string $errorMessage = ''): ?array {
        $status = strtolower(trim($status));
        if (!in_array($status, ['pending', 'running', 'completed', 'failed', 'cancelled'], true)) {
            $status = 'pending';
        }
        $now = app_now();
        $stmt = $this->pdo->prepare("UPDATE memory_jobs
            SET status = :status,
                result = :result,
                error_message = :error_message,
                started_at = CASE WHEN :status_started = 'running' AND started_at IS NULL THEN :now ELSE started_at END,
                finished_at = CASE WHEN :status_finished IN ('completed','failed','cancelled') THEN :now ELSE finished_at END,
                updated_at = :updated_at
            WHERE id = :id");
        $stmt->execute([
            ':status' => $status,
            ':status_started' => $status,
            ':status_finished' => $status,
            ':result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ':error_message' => trim($errorMessage),
            ':now' => $now,
            ':updated_at' => $now,
            ':id' => $id,
        ]);
        return $this->find($id);
    }

    public function updateJob(int $id, array $fields = []): ?array {
        $sets = [];
        $params = [':id' => $id, ':updated_at' => app_now()];
        if (array_key_exists('status', $fields)) {
            $status = strtolower(trim((string)$fields['status']));
            if (!in_array($status, ['pending', 'running', 'completed', 'failed', 'cancelled'], true)) {
                $status = 'pending';
            }
            $sets[] = 'status = :status';
            $params[':status'] = $status;
            if (in_array($status, ['running', 'completed', 'failed', 'cancelled'], true) && !array_key_exists('started_at', $fields)) {
                $sets[] = 'started_at = COALESCE(started_at, :now_started)';
                $params[':now_started'] = app_now();
            }
            if (in_array($status, ['completed', 'failed', 'cancelled'], true) && !array_key_exists('finished_at', $fields)) {
                $sets[] = 'finished_at = :now_finished';
                $params[':now_finished'] = app_now();
            }
        }
        foreach (['payload', 'result'] as $key) {
            if (array_key_exists($key, $fields)) {
                $sets[] = $key . ' = :' . $key;
                $params[':' . $key] = json_encode($fields[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }
        if (array_key_exists('error_message', $fields)) {
            $sets[] = 'error_message = :error_message';
            $params[':error_message'] = trim((string)$fields['error_message']);
        }
        if (array_key_exists('started_at', $fields)) {
            $sets[] = 'started_at = :started_at';
            $params[':started_at'] = $fields['started_at'] !== null ? (string)$fields['started_at'] : null;
        }
        if (array_key_exists('finished_at', $fields)) {
            $sets[] = 'finished_at = :finished_at';
            $params[':finished_at'] = $fields['finished_at'] !== null ? (string)$fields['finished_at'] : null;
        }
        if (empty($sets)) {
            return $this->find($id);
        }
        $sets[] = 'updated_at = :updated_at';
        $stmt = $this->pdo->prepare('UPDATE memory_jobs SET ' . implode(', ', $sets) . ' WHERE id = :id');
        $stmt->execute($params);
        return $this->find($id);
    }

    public function cancel(int $id): ?array {
        return $this->updateStatus($id, 'cancelled', $this->jobResult($id, []));
    }

    private function hydrate(array $row): array {
        foreach (['id'] as $key) {
            if (isset($row[$key])) {
                $row[$key] = (int)$row[$key];
            }
        }
        foreach (['payload', 'result'] as $key) {
            $decoded = json_decode((string)($row[$key] ?? '{}'), true);
            $row[$key] = is_array($decoded) ? $decoded : [];
        }
        return $row;
    }

    private function jobResult(int $id, array $fallback = []): array {
        $job = $this->find($id);
        return is_array($job['result'] ?? null) ? $job['result'] : $fallback;
    }
}
