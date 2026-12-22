<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Helpers\Logger;
use App\Services\JsonResponse;
use PDOException;
use Throwable;

final class ExceptionHandler
{
    public static function handle(Throwable $e): void
    {
        if ($e instanceof MethodNotAllowedException && !headers_sent()) {
            header('Allow: ' . implode(', ', $e->getAllowedMethods()));
        }

        if ($e instanceof HttpException) {
            if ($e->getStatusCode() >= 500) {
                Logger::error($e->getMessage(), ['exception' => get_class($e)]);
            }
            JsonResponse::error($e->getMessage(), $e->getStatusCode(), $e->getErrors());
            return;
        }

        if ($e instanceof PDOException) {
            Logger::error('Database error occurred.', [
                'code' => $e->getCode(),
                'message' => $e->getMessage(),
            ]);
            JsonResponse::error('Database operation failed.', 503);
            return;
        }

        Logger::error('Unhandled server exception.', [
            'exception' => get_class($e),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        JsonResponse::error('Internal server error.', 500);
    }
}
