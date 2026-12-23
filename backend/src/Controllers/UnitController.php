<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Models\UnitRepository;
use App\Services\JsonResponse;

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
        throw new ValidationException([
            'unit' => ['Pieces (pcs) is the only supported product unit.'],
        ]);
    }

    public function update(Request $request): void
    {
        throw new ValidationException([
            'unit' => ['Pieces (pcs) is the only supported product unit.'],
        ]);
    }

    public function destroy(Request $request): void
    {
        throw new ValidationException([
            'unit' => ['Pieces (pcs) is the only supported product unit and cannot be deleted.'],
        ]);
    }
}
