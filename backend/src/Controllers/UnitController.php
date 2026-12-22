<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Http\Request;
use App\Models\UnitRepository;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class UnitController
{
    private UnitRepository $repository;

    public function __construct(?UnitRepository $repository = null)
    {
        $this->repository = $repository ?? new UnitRepository();
    }

    public function index(Request $request): void
    {
        $activeParam = $request->query('is_active');
        $isActive = null;
        if ($activeParam === '0' || $activeParam === 0) {
            $isActive = 0;
        } elseif ($activeParam === '1' || $activeParam === 1) {
            $isActive = 1;
        }

        $units = $this->repository->listAll($isActive);
        JsonResponse::success('Units retrieved.', ['items' => $units]);
    }

    public function store(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'name' => 'required|string|min:1|max:80',
            'short_name' => 'required|string|min:1|max:20',
            'allow_decimal' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $dupField = $this->repository->existsByNameOrShortName($data['name'], $data['short_name']);
        if ($dupField !== null) {
            throw new ConflictException("A unit with this {$dupField} already exists.", [
                $dupField => ["Unit {$dupField} must be unique."],
            ]);
        }

        $id = $this->repository->create([
            'name' => $data['name'],
            'short_name' => $data['short_name'],
            'allow_decimal' => array_key_exists('allow_decimal', $data) ? (bool) $data['allow_decimal'] : false,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);

        $created = $this->repository->findById($id);
        JsonResponse::success('Unit created successfully.', $created ?? ['id' => $id], 201);
    }

    public function update(Request $request): void
    {
        $id = (int) $request->param('id');
        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Unit not found.');
        }

        $data = Validator::validate($request->all(), [
            'name' => 'required|string|min:1|max:80',
            'short_name' => 'required|string|min:1|max:20',
            'allow_decimal' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $dupField = $this->repository->existsByNameOrShortName($data['name'], $data['short_name'], $id);
        if ($dupField !== null) {
            throw new ConflictException("A unit with this {$dupField} already exists.", [
                $dupField => ["Unit {$dupField} must be unique."],
            ]);
        }

        $this->repository->update($id, [
            'name' => $data['name'],
            'short_name' => $data['short_name'],
            'allow_decimal' => array_key_exists('allow_decimal', $data) ? (bool) $data['allow_decimal'] : (bool) $existing['allow_decimal'],
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $existing['is_active'],
        ]);

        $updated = $this->repository->findById($id);
        JsonResponse::success('Unit updated successfully.', $updated ?? []);
    }

    public function destroy(Request $request): void
    {
        $id = (int) $request->param('id');
        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Unit not found.');
        }

        if ($this->repository->countProducts($id) > 0) {
            throw new ConflictException('Cannot delete unit because it is referenced by existing products.');
        }

        $this->repository->delete($id);
        JsonResponse::success('Unit deleted successfully.');
    }
}
