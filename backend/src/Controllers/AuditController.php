<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\AuditService;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class AuditController
{
    private AuditService $service;

    public function __construct(?AuditService $service = null)
    {
        $this->service = $service ?? new AuditService();
    }

    public function index(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'entity_type' => 'nullable|string|max:60',
            'action' => 'nullable|string|max:80',
        ]);
        JsonResponse::success('Audit logs retrieved.', $this->service->listLogs($q));
    }
}
