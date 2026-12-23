<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use PDO;
use Throwable;

final class AuditService
{
    private const SENSITIVE_KEYS = [
        'password',
        'password_hash',
        'token',
        'session_token',
        'secret',
        'local_secret',
        'hmac',
    ];

    public static function log(
        string $action,
        string $entityType,
        ?int $entityId = null,
        ?string $summary = null,
        ?array $beforeData = null,
        ?array $afterData = null,
        ?string $actor = null
    ): void {
        try {
            $pdo = Database::connect();
            $userId = null;

            $newPayload = $afterData ?? [];
            if ($summary !== null && $summary !== '') {
                $newPayload['_summary'] = $summary;
            }
            if ($actor !== null && $actor !== '') {
                $newPayload['_actor'] = $actor;
            }

            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, old_values, new_values)
                 VALUES (:user_id, :action, :entity_type, :entity_id, :old_values, :new_values)'
            );
            $stmt->execute([
                'user_id' => $userId,
                'action' => substr($action, 0, 80),
                'entity_type' => substr($entityType, 0, 80),
                'entity_id' => $entityId,
                'old_values' => $beforeData !== null
                    ? json_encode(self::redact($beforeData), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    : null,
                'new_values' => $newPayload !== []
                    ? json_encode(self::redact($newPayload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    : null,
            ]);
        } catch (Throwable) {
            // Audit logging must never break the primary business transaction
        }
    }

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}}
     */
    public function listLogs(array $filters = []): array
    {
        $pdo = Database::connect();
        $where = [];
        $params = [];

        if (!empty($filters['entity_type'])) {
            $where[] = 'al.entity_type = :entity_type';
            $params['entity_type'] = $filters['entity_type'];
        }
        if (!empty($filters['action'])) {
            $where[] = 'al.action = :action';
            $params['action'] = $filters['action'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs al {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $stmt = $pdo->prepare(
            "SELECT
                al.id,
                al.user_id,
                u.username AS actor,
                al.action,
                al.entity_type,
                al.entity_id,
                al.old_values,
                al.new_values,
                al.created_at
             FROM audit_logs al
             LEFT JOIN users u ON u.id = al.user_id
             {$whereSql}
             ORDER BY al.id DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    private static function redact(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::SENSITIVE_KEYS, true)) {
                $out[$k] = '[REDACTED]';
                continue;
            }
            $out[$k] = is_array($v) ? self::redact($v) : $v;
        }
        return $out;
    }
}
