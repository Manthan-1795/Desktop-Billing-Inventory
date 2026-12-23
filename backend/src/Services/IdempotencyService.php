<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Exceptions\BadRequestException;
use App\Exceptions\ConflictException;
use App\Http\Request;
use PDO;
use PDOException;
use Throwable;

final class IdempotencyService
{
    private const TTL_HOURS = 24;

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::connect();
    }

    /**
     * Executes a mutating controller action with backend idempotency protection
     * when the X-Idempotency-Key header is provided.
     */
    public function execute(Request $request, callable $handler): void
    {
        $rawKey = trim((string) ($request->header('x-idempotency-key', '') ?? ''));
        if ($rawKey === '') {
            $handler($request);
            return;
        }

        if (strlen($rawKey) > 128 || !preg_match('/^[A-Za-z0-9._:-]+$/', $rawKey)) {
            throw new BadRequestException('Invalid X-Idempotency-Key format.');
        }

        $endpoint = strtoupper($request->method()) . ':' . $request->path();
        $requestHash = $this->computeRequestHash($request->all());

        // Opportunistic cleanup of expired keys (1 in 20 requests to keep overhead minimal)
        if (random_int(1, 20) === 1) {
            $this->purgeExpired();
        }

        $acquired = $this->tryAcquire($rawKey, $endpoint, $requestHash);
        if ($acquired !== null) {
            // Existing record found
            if ($acquired['status'] === 'completed') {
                if (!hash_equals((string) $acquired['request_hash'], $requestHash)) {
                    throw new ConflictException(
                        'Idempotency key was already used with different request data.'
                    );
                }
                $code = (int) ($acquired['response_code'] ?? 200);
                $body = (string) ($acquired['response_body'] ?? '');
                if (!headers_sent()) {
                    http_response_code($code);
                    header('Content-Type: application/json; charset=utf-8');
                    header('X-Idempotent-Replay: 1');
                }
                echo $body;
                return;
            }

            if ($acquired['status'] === 'processing') {
                throw new ConflictException(
                    'This operation is still processing. Please wait before retrying.'
                );
            }

            // status === 'failed': allow safe retry if payload matches (or replace if expired)
            if (!hash_equals((string) $acquired['request_hash'], $requestHash)) {
                throw new ConflictException(
                    'Idempotency key was already used with different request data.'
                );
            }
            $this->markProcessing((int) $acquired['id']);
        }

        $level = ob_get_level();
        ob_start();
        try {
            $handler($request);
            $output = (string) ob_get_clean();
            $statusCode = http_response_code();
            if ($statusCode === false || $statusCode < 100) {
                $statusCode = 200;
            }

            if ($statusCode >= 200 && $statusCode < 300) {
                $this->markCompleted($rawKey, $endpoint, $statusCode, $output);
            } else {
                $this->markFailed($rawKey, $endpoint);
            }

            echo $output;
        } catch (Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $this->markFailed($rawKey, $endpoint);
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getStatus(string $key, ?string $endpoint = null): ?array
    {
        $cleanKey = trim($key);
        if ($cleanKey === '' || strlen($cleanKey) > 128) {
            return null;
        }

        if ($endpoint !== null && $endpoint !== '') {
            $stmt = $this->pdo->prepare(
                'SELECT idempotency_key, endpoint, status, response_code, response_body, created_at, updated_at, expires_at
                 FROM idempotency_keys
                 WHERE idempotency_key = :k AND endpoint = :e
                 LIMIT 1'
            );
            $stmt->execute(['k' => $cleanKey, 'e' => $endpoint]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT idempotency_key, endpoint, status, response_code, response_body, created_at, updated_at, expires_at
                 FROM idempotency_keys
                 WHERE idempotency_key = :k
                 ORDER BY id DESC
                 LIMIT 1'
            );
            $stmt->execute(['k' => $cleanKey]);
        }

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $decodedBody = null;
        if (!empty($row['response_body'])) {
            $tmp = json_decode((string) $row['response_body'], true);
            if (is_array($tmp)) {
                $decodedBody = $tmp;
            }
        }

        return [
            'idempotency_key' => $row['idempotency_key'],
            'endpoint' => $row['endpoint'],
            'status' => $row['status'],
            'response_code' => $row['response_code'] !== null ? (int) $row['response_code'] : null,
            'response' => $decodedBody,
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    public function purgeExpired(): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM idempotency_keys WHERE expires_at < UTC_TIMESTAMP()');
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * @return array<string, mixed>|null Returns null if newly acquired, or existing row if duplicate.
     */
    private function tryAcquire(string $key, string $endpoint, string $requestHash): ?array
    {
        $expiresAt = gmdate('Y-m-d H:i:s', time() + (self::TTL_HOURS * 3600));
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO idempotency_keys (idempotency_key, endpoint, request_hash, status, expires_at)
                 VALUES (:k, :e, :h, 'processing', :exp)"
            );
            $stmt->execute([
                'k' => $key,
                'e' => $endpoint,
                'h' => $requestHash,
                'exp' => $expiresAt,
            ]);
            return null;
        } catch (PDOException $e) {
            // 23000 = Integrity constraint violation (Duplicate key)
            if ((string) $e->getCode() !== '23000') {
                throw $e;
            }
        }

        $sel = $this->pdo->prepare(
            'SELECT * FROM idempotency_keys WHERE idempotency_key = :k AND endpoint = :e LIMIT 1'
        );
        $sel->execute(['k' => $key, 'e' => $endpoint]);
        $existing = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            throw new ConflictException('Unable to acquire idempotency lock. Please retry.');
        }

        // If expired and not completed, clean up and re-acquire
        if ($existing['status'] !== 'completed' && strtotime((string) $existing['expires_at'] . ' UTC') < time()) {
            $del = $this->pdo->prepare('DELETE FROM idempotency_keys WHERE id = :id');
            $del->execute(['id' => (int) $existing['id']]);
            return $this->tryAcquire($key, $endpoint, $requestHash);
        }

        return $existing;
    }

    private function markProcessing(int $id): void
    {
        $expiresAt = gmdate('Y-m-d H:i:s', time() + (self::TTL_HOURS * 3600));
        $stmt = $this->pdo->prepare(
            "UPDATE idempotency_keys SET status = 'processing', expires_at = :exp WHERE id = :id"
        );
        $stmt->execute(['exp' => $expiresAt, 'id' => $id]);
    }

    private function markCompleted(string $key, string $endpoint, int $code, string $body): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE idempotency_keys
             SET status = 'completed', response_code = :c, response_body = :b
             WHERE idempotency_key = :k AND endpoint = :e"
        );
        $stmt->execute([
            'c' => $code,
            'b' => $body,
            'k' => $key,
            'e' => $endpoint,
        ]);
    }

    private function markFailed(string $key, string $endpoint): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE idempotency_keys SET status = 'failed' WHERE idempotency_key = :k AND endpoint = :e AND status = 'processing'"
        );
        $stmt->execute(['k' => $key, 'e' => $endpoint]);
    }

    private function computeRequestHash(array $payload): string
    {
        $normalized = $this->recursiveKeySort($payload);
        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function recursiveKeySort(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $isAssoc = array_keys($value) !== range(0, count($value) - 1);
        if ($isAssoc) {
            ksort($value);
        }
        foreach ($value as $k => $v) {
            $value[$k] = $this->recursiveKeySort($v);
        }
        return $value;
    }
}
