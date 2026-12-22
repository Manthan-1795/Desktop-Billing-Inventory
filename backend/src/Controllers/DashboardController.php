<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\DashboardService;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class DashboardController
{
    private DashboardService $service;

    public function __construct(?DashboardService $service = null)
    {
        $this->service = $service ?? new DashboardService();
    }

    public function index(Request $request): void
    {
        $query = $request->allQuery();
        $validated = Validator::validate($query, [
            'range' => 'nullable|in:7d,30d,month,year',
        ]);

        $range = $validated['range'] ?? '7d';
        $data = $this->service->getDashboardData($range);

        JsonResponse::success('Dashboard summary retrieved.', $data);
    }
}
