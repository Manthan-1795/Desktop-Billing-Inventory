<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Models\ExpenseRepository;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class ExpenseController
{
    private ExpenseRepository $repository;

    public function __construct(?ExpenseRepository $repository = null)
    {
        $this->repository = $repository ?? new ExpenseRepository();
    }

    public function categories(Request $request): void
    {
        JsonResponse::success('Expense categories retrieved.', ['items' => $this->repository->listCategories()]);
    }

    public function index(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
            'expense_category_id' => 'nullable|integer|min_value:1',
            'payment_method' => 'nullable|in:all,cash,upi,card,bank_transfer,cheque,other',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
        ]);

        $res = $this->repository->paginate([
            'page' => $q['page'] ?? 1,
            'per_page' => $q['per_page'] ?? 15,
            'search' => $q['search'] ?? '',
            'expense_category_id' => $q['expense_category_id'] ?? null,
            'payment_method' => ($q['payment_method'] ?? 'all') === 'all' ? null : $q['payment_method'],
            'date_from' => $q['date_from'] ?? null,
            'date_to' => $q['date_to'] ?? null,
        ]);

        JsonResponse::success('Expenses retrieved.', $res);
    }

    public function show(Request $request): void
    {
        $exp = $this->repository->findById((int) $request->param('id'));
        if ($exp === null) {
            throw new NotFoundException('Expense not found.');
        }
        JsonResponse::success('Expense retrieved.', $exp);
    }

    public function store(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'expense_category_id' => 'required|integer|min_value:1',
            'expense_date' => 'required|date|not_future',
            'title' => 'required|string|min:1|max:150',
            'vendor_name' => 'nullable|string|max:150',
            'amount' => 'required|decimal:2|positive|max_value:99999999.99',
            'gst_amount' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
            'payment_method' => 'required|in:cash,upi,card,bank_transfer,cheque,other',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:1000',
        ]);

        if (!$this->repository->categoryExists((int) $data['expense_category_id'])) {
            throw new ValidationException(['expense_category_id' => ['Selected expense category does not exist.']]);
        }

        $amtPaise = (int) round(((float) $data['amount']) * 100, 0, PHP_ROUND_HALF_UP);
        $gstPaise = (int) round(((float) ($data['gst_amount'] ?? 0)) * 100, 0, PHP_ROUND_HALF_UP);
        $totalPaise = $amtPaise + $gstPaise;

        $id = $this->repository->create([
            'expense_category_id' => (int) $data['expense_category_id'],
            'expense_number' => 'EXP-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2))),
            'expense_date' => $data['expense_date'],
            'title' => $data['title'],
            'vendor_name' => $data['vendor_name'] ?? null,
            'amount' => $this->fromPaise($amtPaise),
            'gst_amount' => $this->fromPaise($gstPaise),
            'total_amount' => $this->fromPaise($totalPaise),
            'payment_method' => $data['payment_method'],
            'reference_number' => $data['reference_number'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        $created = $this->repository->findById($id);
        JsonResponse::success('Expense recorded.', $created ?? ['id' => $id], 201);
    }

    public function update(Request $request): void
    {
        $id = (int) $request->param('id');
        if ($this->repository->findById($id) === null) {
            throw new NotFoundException('Expense not found.');
        }

        $data = Validator::validate($request->all(), [
            'expense_category_id' => 'required|integer|min_value:1',
            'expense_date' => 'required|date|not_future',
            'title' => 'required|string|min:1|max:150',
            'vendor_name' => 'nullable|string|max:150',
            'amount' => 'required|decimal:2|positive|max_value:99999999.99',
            'gst_amount' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
            'payment_method' => 'required|in:cash,upi,card,bank_transfer,cheque,other',
            'reference_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:1000',
        ]);

        if (!$this->repository->categoryExists((int) $data['expense_category_id'])) {
            throw new ValidationException(['expense_category_id' => ['Selected expense category does not exist.']]);
        }

        $amtPaise = (int) round(((float) $data['amount']) * 100, 0, PHP_ROUND_HALF_UP);
        $gstPaise = (int) round(((float) ($data['gst_amount'] ?? 0)) * 100, 0, PHP_ROUND_HALF_UP);
        $totalPaise = $amtPaise + $gstPaise;

        $this->repository->update($id, [
            'expense_category_id' => (int) $data['expense_category_id'],
            'expense_date' => $data['expense_date'],
            'title' => $data['title'],
            'vendor_name' => $data['vendor_name'] ?? null,
            'amount' => $this->fromPaise($amtPaise),
            'gst_amount' => $this->fromPaise($gstPaise),
            'total_amount' => $this->fromPaise($totalPaise),
            'payment_method' => $data['payment_method'],
            'reference_number' => $data['reference_number'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        JsonResponse::success('Expense updated.', $this->repository->findById($id) ?? []);
    }

    private function fromPaise(int $paise): string
    {
        return sprintf('%d.%02d', intdiv(abs($paise), 100), abs($paise) % 100);
    }
}
