<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\JsonResponse;
use App\Services\PurchaseService;
use App\Validators\Validator;

final class PurchaseController
{
    private PurchaseService $service;

    public function __construct(?PurchaseService $service = null)
    {
        $this->service = $service ?? new PurchaseService();
    }

    public function index(Request $request): void
    {
        $query = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
            'supplier_id' => 'nullable|integer|min_value:1',
            'status' => 'nullable|in:all,draft,received,cancelled',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'sort_by' => 'nullable|in:purchase_date,purchase_number,total_amount,created_at',
            'sort_dir' => 'nullable|in:asc,desc,ASC,DESC',
        ]);

        $status = ($query['status'] ?? 'all') === 'all' ? null : $query['status'];

        $result = $this->service->list([
            'page' => $query['page'] ?? 1,
            'per_page' => $query['per_page'] ?? 15,
            'search' => $query['search'] ?? '',
            'supplier_id' => $query['supplier_id'] ?? null,
            'status' => $status,
            'date_from' => $query['date_from'] ?? null,
            'date_to' => $query['date_to'] ?? null,
            'sort_by' => $query['sort_by'] ?? 'purchase_date',
            'sort_dir' => $query['sort_dir'] ?? 'desc',
        ]);

        JsonResponse::success('Purchases retrieved.', $result);
    }

    public function show(Request $request): void
    {
        $id = (int) $request->param('id');
        $purchase = $this->service->getDetail($id);
        JsonResponse::success('Purchase retrieved.', $purchase);
    }

    public function store(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'supplier_id' => 'required|integer|min_value:1',
            'supplier_invoice_number' => 'nullable|string|max:60',
            'purchase_date' => 'required|date|not_future',
            'due_date' => 'nullable|date',
            'supply_type' => 'nullable|in:intra_state,inter_state',
            'is_tax_inclusive' => 'nullable|boolean',
            'auto_round_off' => 'nullable|boolean',
            'status' => 'nullable|in:draft,received',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array',
        ]);

        $created = $this->service->create($data);
        JsonResponse::success('Purchase created successfully.', $created, 201);
    }

    public function update(Request $request): void
    {
        $id = (int) $request->param('id');
        $data = Validator::validate($request->all(), [
            'supplier_id' => 'required|integer|min_value:1',
            'supplier_invoice_number' => 'nullable|string|max:60',
            'purchase_date' => 'required|date|not_future',
            'due_date' => 'nullable|date',
            'supply_type' => 'nullable|in:intra_state,inter_state',
            'is_tax_inclusive' => 'nullable|boolean',
            'auto_round_off' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array',
        ]);

        $updated = $this->service->updateDraft($id, $data);
        JsonResponse::success('Draft purchase updated successfully.', $updated);
    }

    public function receive(Request $request): void
    {
        $id = (int) $request->param('id');
        $received = $this->service->receiveDraft($id);
        JsonResponse::success('Purchase received into inventory.', $received);
    }

    public function cancel(Request $request): void
    {
        $id = (int) $request->param('id');
        $cancelled = $this->service->cancel($id);
        JsonResponse::success('Purchase cancelled.', $cancelled);
    }
}
