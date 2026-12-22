<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Http\Request;
use App\Models\SupplierRepository;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class SupplierController
{
    private SupplierRepository $repository;

    public function __construct(?SupplierRepository $repository = null)
    {
        $this->repository = $repository ?? new SupplierRepository();
    }

    public function index(Request $request): void
    {
        $query = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
            'is_active' => 'nullable|in:all,0,1',
            'sort_by' => 'nullable|in:name,created_at,outstanding_balance',
            'sort_dir' => 'nullable|in:asc,desc,ASC,DESC',
        ]);

        $isActive = null;
        if (isset($query['is_active']) && $query['is_active'] !== 'all') {
            $isActive = (int) $query['is_active'];
        }

        $result = $this->repository->paginate([
            'page' => $query['page'] ?? 1,
            'per_page' => $query['per_page'] ?? 15,
            'search' => $query['search'] ?? '',
            'is_active' => $isActive,
            'sort_by' => $query['sort_by'] ?? 'name',
            'sort_dir' => $query['sort_dir'] ?? 'asc',
        ]);

        JsonResponse::success('Suppliers retrieved.', $result);
    }

    public function show(Request $request): void
    {
        $id = (int) $request->param('id');
        $supplier = $this->repository->findById($id);
        if ($supplier === null) {
            throw new NotFoundException('Supplier not found.');
        }

        $supplier['recent_purchases'] = $this->repository->getRecentPurchases($id, 5);
        $supplier['recent_payments'] = $this->repository->getRecentPayments($id, 5);

        JsonResponse::success('Supplier retrieved.', $supplier);
    }

    public function store(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'name' => 'required|string|min:1|max:150',
            'contact_person' => 'nullable|string|max:120',
            'phone' => 'nullable|phone',
            'email' => 'nullable|email|max:150',
            'gstin' => 'nullable|gstin',
            'state_name' => 'nullable|string|max:100',
            'state_code' => 'nullable|state_code',
            'address' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);

        $gstin = !empty($data['gstin']) ? strtoupper($data['gstin']) : null;
        $email = !empty($data['email']) ? strtolower($data['email']) : null;

        if ($gstin !== null && $this->repository->existsByGstin($gstin)) {
            throw new ConflictException('A supplier with this GSTIN already exists.', [
                'gstin' => ['GSTIN must be unique.'],
            ]);
        }
        if ($email !== null && $this->repository->existsByEmail($email)) {
            throw new ConflictException('A supplier with this email already exists.', [
                'email' => ['Email must be unique.'],
            ]);
        }

        $id = $this->repository->create([
            'name' => $data['name'],
            'contact_person' => $data['contact_person'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $email,
            'gstin' => $gstin,
            'state_name' => $data['state_name'] ?? null,
            'state_code' => $data['state_code'] ?? null,
            'address' => $data['address'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'notes' => $data['notes'] ?? null,
        ]);

        $created = $this->repository->findById($id);
        JsonResponse::success('Supplier created successfully.', $created ?? ['id' => $id], 201);
    }

    public function update(Request $request): void
    {
        $id = (int) $request->param('id');
        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Supplier not found.');
        }

        $data = Validator::validate($request->all(), [
            'name' => 'required|string|min:1|max:150',
            'contact_person' => 'nullable|string|max:120',
            'phone' => 'nullable|phone',
            'email' => 'nullable|email|max:150',
            'gstin' => 'nullable|gstin',
            'state_name' => 'nullable|string|max:100',
            'state_code' => 'nullable|state_code',
            'address' => 'nullable|string|max:1000',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);

        $gstin = array_key_exists('gstin', $data)
            ? (!empty($data['gstin']) ? strtoupper($data['gstin']) : null)
            : $existing['gstin'];
        $email = array_key_exists('email', $data)
            ? (!empty($data['email']) ? strtolower($data['email']) : null)
            : $existing['email'];

        if ($gstin !== null && $this->repository->existsByGstin($gstin, $id)) {
            throw new ConflictException('A supplier with this GSTIN already exists.', [
                'gstin' => ['GSTIN must be unique.'],
            ]);
        }
        if ($email !== null && $this->repository->existsByEmail($email, $id)) {
            throw new ConflictException('A supplier with this email already exists.', [
                'email' => ['Email must be unique.'],
            ]);
        }

        $this->repository->update($id, [
            'name' => $data['name'],
            'contact_person' => array_key_exists('contact_person', $data) ? $data['contact_person'] : $existing['contact_person'],
            'phone' => array_key_exists('phone', $data) ? $data['phone'] : $existing['phone'],
            'email' => $email,
            'gstin' => $gstin,
            'state_name' => array_key_exists('state_name', $data) ? $data['state_name'] : $existing['state_name'],
            'state_code' => array_key_exists('state_code', $data) ? $data['state_code'] : $existing['state_code'],
            'address' => array_key_exists('address', $data) ? $data['address'] : $existing['address'],
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $existing['is_active'],
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $existing['notes'],
        ]);

        $updated = $this->repository->findById($id);
        JsonResponse::success('Supplier updated successfully.', $updated ?? []);
    }

    public function updateStatus(Request $request): void
    {
        $id = (int) $request->param('id');
        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Supplier not found.');
        }

        $data = Validator::validate($request->all(), [
            'is_active' => 'required|boolean',
        ]);

        $this->repository->updateStatus($id, (bool) $data['is_active']);
        $updated = $this->repository->findById($id);
        JsonResponse::success('Supplier status updated.', $updated ?? []);
    }
}
