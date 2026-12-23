<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Config\Env;

final class CorsMiddleware
{
    public static function handle(): bool
    {
        $allowedOrigin = Env::get('CORS_ORIGIN', 'http://127.0.0.1:5173');
        $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

        $localOrigins = [
            $allowedOrigin,
            'http://127.0.0.1:5173',
            'http://localhost:5173',
        ];

        if (Env::get('APP_ENV') === 'production') {
            $localOrigins[] = 'null';
        }

        if ($requestOrigin !== '' && in_array($requestOrigin, $localOrigins, true)) {
            header('Access-Control-Allow-Origin: ' . $requestOrigin);
        } else {
            header('Access-Control-Allow-Origin: ' . $allowedOrigin);
        }

        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-DBI-Client, X-Idempotency-Key');
        header('Access-Control-Expose-Headers: X-Idempotent-Replay');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            http_response_code(204);
            return false;
        }

        $expectedSecret = Env::get('DBI_LOCAL_SECRET', '');
        if ($expectedSecret !== '') {
            $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
            $isHealth = in_array($path, [
                '/api/health',
                '/api/health/database',
                '/api/v1/health',
                '/api/v1/health/database',
            ], true);

            if (!$isHealth) {
                $provided = (string) ($_SERVER['HTTP_X_DBI_CLIENT'] ?? '');
                if ($provided === '' || !hash_equals($expectedSecret, $provided)) {
                    http_response_code(403);
                    header('Content-Type: application/json');
                    echo json_encode([
                        'success' => false,
                        'message' => 'Forbidden: invalid local client context.',
                    ]);
                    return false;
                }
            }
        }

        return true;
    }
}
