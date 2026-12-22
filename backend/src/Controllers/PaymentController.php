<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\JsonResponse;
use App\Services\PaymentService;
use App\Validators\Validator;

final class PaymentController
{
    private PaymentService $service;

    public function __construct(?PaymentService $service = null)
    {
        $this->service = $service ?? new PaymentService();
    }

    public function indexCustomer(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
            'payment_method' => 'nullable|in:all,cash,upi,card,bank_transfer,cheque,other',
            'status' => 'nullable|in:all,completed,reversed',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
        ]);

        $res = $this->service->listCustomerPayments([
            'page' => $q['page'] ?? 1,
            'per_page' => $q['per_page'] ?? 15,
            'search' => $q['search'] ?? '',
            'payment_method' => ($q['payment_method'] ?? 'all') === 'all' ? null : $q['payment_method'],
            'status' => ($q['status'] ?? 'all') === 'all' ? null : $q['status'],
            'date_from' => $q['date_from'] ?? null,
            'date_to' => $q['date_to'] ?? null,
        ]);

        JsonResponse::success('Customer payments retrieved.', $res);
    }

    public function showCustomer(Request $request): void
    {
        JsonResponse::success('Payment retrieved.', $this->service->getCustomerPayment((int) $request->param('id')));
    }

    public function storeCustomer(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'invoice_id' => 'required|integer|min_value:1',
            'payment_date' => 'required|date|not_future',
            'amount' => 'required|decimal:2|positive|max_value:99999999.99',
            'payment_method' => 'required|in:cash,upi,card,bank_transfer,cheque,other',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        $created = $this->service->recordCustomerPayment($data);
        JsonResponse::success('Customer payment recorded.', $created, 201);
    }

    public function reverseCustomer(Request $request): void
    {
        $reversed = $this->service->reverseCustomerPayment((int) $request->param('id'));
        JsonResponse::success('Customer payment reversed.', $reversed);
    }

    public function indexSupplier(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
            'payment_method' => 'nullable|in:all,cash,upi,card,bank_transfer,cheque,other',
            'status' => 'nullable|in:all,completed,reversed',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
        ]);

        $res = $this->service->listSupplierPayments([
            'page' => $q['page'] ?? 1,
            'per_page' => $q['per_page'] ?? 15,
            'search' => $q['search'] ?? '',
            'payment_method' => ($q['payment_method'] ?? 'all') === 'all' ? null : $q['payment_method'],
            'status' => ($q['status'] ?? 'all') === 'all' ? null : $q['status'],
            'date_from' => $q['date_from'] ?? null,
            'date_to' => $q['date_to'] ?? null,
        ]);

        JsonResponse::success('Supplier payments retrieved.', $res);
    }

    public function showSupplier(Request $request): void
    {
        JsonResponse::success('Supplier payment retrieved.', $this->service->getSupplierPayment((int) $request->param('id')));
    }

    public function storeSupplier(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'purchase_id' => 'required|integer|min_value:1',
            'payment_date' => 'required|date|not_future',
            'amount' => 'required|decimal:2|positive|max_value:99999999.99',
            'payment_method' => 'required|in:cash,upi,card,bank_transfer,cheque,other',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        $created = $this->service->recordSupplierPayment($data);
        JsonResponse::success('Supplier payment recorded.', $created, 201);
    }

    public function reverseSupplier(Request $request): void
    {
        $reversed = $this->service->reverseSupplierPayment((int) $request->param('id'));
        JsonResponse::success('Supplier payment reversed.', $reversed);
    }
}
