<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\InventoryService;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class InventoryController
{
    private InventoryService $service;

    public function __construct(?InventoryService $service = null)
    {
        $this->service = $service ?? new InventoryService();
    }

    public function summary(Request $request): void
    {
        $data = $this->service->getSummary();
        JsonResponse::success('Inventory summary retrieved.', $data);
    }

    public function variants(Request $request): void
    {
        $query = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'product_id' => 'nullable|integer|min_value:1',
            'size' => 'nullable|string|max:30',
            'colour' => 'nullable|string|max:60',
            'stock_status' => 'nullable|in:all,in_stock,low_stock,out_of_stock',
            'search' => 'nullable|string|max:120',
        ]);

        $stockStatus = ($query['stock_status'] ?? 'all') === 'all' ? '' : $query['stock_status'];

        $result = $this->service->listVariants([
            'page' => $query['page'] ?? 1,
            'per_page' => $query['per_page'] ?? 20,
            'product_id' => $query['product_id'] ?? null,
            'size' => $query['size'] ?? null,
            'colour' => $query['colour'] ?? null,
            'stock_status' => $stockStatus,
            'search' => $query['search'] ?? '',
        ]);

        JsonResponse::success('Product variants retrieved.', $result);
    }

    public function movements(Request $request): void
    {
        $query = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'product_id' => 'nullable|integer|min_value:1',
            'variant_id' => 'nullable|integer|min_value:1',
            'size' => 'nullable|string|max:30',
            'colour' => 'nullable|string|max:60',
            'movement_type' => 'nullable|in:all,opening,adjustment_in,adjustment_out,purchase,sale,sales_return,purchase_return,invoice_cancel,purchase_cancel',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'search' => 'nullable|string|max:120',
        ]);

        $movementType = ($query['movement_type'] ?? 'all') === 'all' ? null : $query['movement_type'];

        $result = $this->service->listMovements([
            'page' => $query['page'] ?? 1,
            'per_page' => $query['per_page'] ?? 20,
            'product_id' => $query['product_id'] ?? null,
            'variant_id' => $query['variant_id'] ?? null,
            'size' => $query['size'] ?? null,
            'colour' => $query['colour'] ?? null,
            'movement_type' => $movementType,
            'date_from' => $query['date_from'] ?? null,
            'date_to' => $query['date_to'] ?? null,
            'search' => $query['search'] ?? '',
        ]);

        JsonResponse::success('Stock movements retrieved.', $result);
    }

    public function storeAdjustment(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'product_id' => 'required|integer|min_value:1',
            'variant_id' => 'nullable|integer|min_value:1',
            'direction' => 'required|in:increase,decrease',
            'quantity' => 'required|integer|positive|max_value:1000000',
            'adjustment_date' => 'required|date|not_future',
            'reason_type' => 'required|in:damage,loss,expired,audit_correction,opening_stock,other',
            'notes' => 'nullable|string|max:500',
        ]);

        $result = $this->service->createAdjustment($data);
        JsonResponse::success('Stock adjustment recorded successfully.', $result, 201);
    }

    public function updateVariantMinStock(Request $request): void
    {
        $variantId = (int) $request->param('id');
        $data = Validator::validate($request->all(), [
            'min_stock_level' => 'required|integer|min_value:0|max_value:1000000',
        ]);

        $updated = $this->service->updateVariantMinStock($variantId, (int) $data['min_stock_level']);
        JsonResponse::success('Variant minimum stock threshold updated.', $updated);
    }

    public function reconcile(Request $request): void
    {
        JsonResponse::success('Stock reconciliation completed.', $this->service->reconcileStock());
    }
}
