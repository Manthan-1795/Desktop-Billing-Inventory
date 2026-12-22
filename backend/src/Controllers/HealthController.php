<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Helpers\Logger;
use App\Http\Request;
use App\Services\JsonResponse;
use PDOException;

final class HealthController
{
    public function health(Request $request): void
    {
        JsonResponse::success('PHP API is running.', [
            'status' => 'ok',
            'php_version' => PHP_VERSION,
            'timestamp' => gmdate('c'),
        ]);
    }

    public function database(Request $request): void
    {
        try {
            $pdo = Database::connect();
            $stmt = $pdo->prepare('SELECT VERSION() AS mysql_version, NOW() AS server_time');
            $stmt->execute();
            $row = $stmt->fetch();

            JsonResponse::success('MySQL database connection verified.', [
                'status' => 'ok',
                'mysql_version' => $row['mysql_version'] ?? null,
                'server_time' => $row['server_time'] ?? null,
            ]);
        } catch (PDOException $e) {
            Logger::error('Database health check failed.', ['code' => $e->getCode()]);
            JsonResponse::error(
                'Database connection failed. Check MySQL service and backend/.env credentials.',
                503
            );
        }
    }
}
