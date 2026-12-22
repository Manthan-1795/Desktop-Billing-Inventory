<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Http\Request;
use App\Models\CategoryRepository;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class CategoryController
{
    private CategoryRepository $repository;

    public function __construct(?CategoryRepository $repository = null)
    {
        $this->repository = $repository ?? new CategoryRepository();
    }

    public function index(Request $request): void
    {
        $search = trim((string) $request->query('search', ''));
        $activeParam = $request->query('is_active');
        $isActive = $activeParam !== null && $activeParam !== '' ? (int) (bool) filter_var($activeParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
        if ($activeParam === '0' || $activeParam === 0) {
            $isActive = 0;
        } elseif ($activeParam === '1' || $activeParam === 1) {
            $isActive = 1;
        }

        $categories = $this->repository->listAll($search, $isActive);
        JsonResponse::success('Categories retrieved.', ['items' => $categories]);
    }

    public function show(Request $request): void
    {
        $id = (int) $request->param('id');
        $category = $this->repository->findById($id);
        if ($category === null) {
            throw new NotFoundException('Category not found.');
        }

        JsonResponse::success('Category retrieved.', $category);
    }

    public function store(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'name' => 'required|string|min:1|max:120',
            'description' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        if ($this->repository->existsByName($data['name'])) {
            throw new ConflictException('A category with this name already exists.', [
                'name' => ['Category name must be unique.'],
            ]);
        }

        $id = $this->repository->create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);

        $created = $this->repository->findById($id);
        JsonResponse::success('Category created successfully.', $created ?? ['id' => $id], 201);
    }

    public function update(Request $request): void
    {
        $id = (int) $request->param('id');
        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Category not found.');
        }

        $data = Validator::validate($request->all(), [
            'name' => 'required|string|min:1|max:120',
            'description' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        if ($this->repository->existsByName($data['name'], $id)) {
            throw new ConflictException('A category with this name already exists.', [
                'name' => ['Category name must be unique.'],
            ]);
        }

        $this->repository->update($id, [
            'name' => $data['name'],
            'description' => array_key_exists('description', $data) ? $data['description'] : $existing['description'],
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $existing['is_active'],
        ]);

        $updated = $this->repository->findById($id);
        JsonResponse::success('Category updated successfully.', $updated ?? []);
    }

    public function destroy(Request $request): void
    {
        $id = (int) $request->param('id');
        $existing = $this->repository->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Category not found.');
        }

        if ($this->repository->countProducts($id) > 0) {
            throw new ConflictException('Cannot delete category because it is referenced by existing products.');
        }

        $this->repository->delete($id);
        JsonResponse::success('Category deleted successfully.');
    }
}
