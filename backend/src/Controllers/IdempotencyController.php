<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\IdempotencyService;
use App\Services\JsonResponse;

final class IdempotencyController
{
    private IdempotencyService $service;

    public function __construct(?IdempotencyService $service = null)
    {
        $this->service = $service ?? new IdempotencyService();
    }

    public function show(Request $request): void
    {
        $key = (string) $request->param('key', '');
        $endpoint = $request->query('endpoint');
        $status = $this->service->getStatus($key, is_string($endpoint) ? $endpoint : null);
        if ($status === null) {
            JsonResponse::success('Idempotency key not found.', ['status' => 'not_found']);
            return;
        }
        JsonResponse::success('Idempotency status retrieved.', $status);
    }
}
