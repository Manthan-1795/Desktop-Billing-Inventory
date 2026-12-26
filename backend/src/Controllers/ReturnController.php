<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\JsonResponse;
use App\Services\ReturnService;
use App\Validators\Validator;

final class ReturnController
{
    private ReturnService $service;

    public function __construct(?ReturnService $service = null)
    {
        $this->service = $service ?? new ReturnService();
    }

    public function sources(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'kind' => 'required|in:sales,purchase',
            'document_id' => 'nullable|integer|min_value:1',
            'barcode' => 'nullable|string|max:64',
            'search' => 'nullable|string|max:120',
        ]);
        JsonResponse::success('Return sources retrieved.', $this->service->sources($q));
    }

    public function indexSales(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
        ]);
        JsonResponse::success('Sales returns retrieved.', $this->service->listSalesReturns($q));
    }

    public function showSales(Request $request): void
    {
        JsonResponse::success('Sales return retrieved.', $this->service->getSalesReturn((int) $request->param('id')));
    }

    public function storeSales(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'invoice_id' => 'required|integer|min_value:1',
            'return_date' => 'required|date|not_future',
            'refund_amount' => 'nullable|decimal:2|min_value:0',
            'refund_method' => 'nullable|in:cash,upi,card,bank_transfer,credit_note,none',
            'reason' => 'nullable|string|max:255',
            'items' => 'required|array',
        ]);
        JsonResponse::success('Sales return recorded.', $this->service->createSalesReturn($data), 201);
    }

    public function indexPurchases(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
        ]);
        JsonResponse::success('Purchase returns retrieved.', $this->service->listPurchaseReturns($q));
    }

    public function showPurchase(Request $request): void
    {
        JsonResponse::success('Purchase return retrieved.', $this->service->getPurchaseReturn((int) $request->param('id')));
    }

    public function storePurchase(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'purchase_id' => 'required|integer|min_value:1',
            'return_date' => 'required|date|not_future',
            'reason' => 'nullable|string|max:255',
            'items' => 'required|array',
        ]);
        JsonResponse::success('Purchase return recorded.', $this->service->createPurchaseReturn($data), 201);
    }
}
