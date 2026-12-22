<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\InventoryRepository;
use App\Models\ProductRepository;
use App\Models\ProductVariantRepository;
use PDO;

final class InventoryService
{
    private InventoryRepository $inventory;
    private ProductRepository $products;
    private ProductVariantRepository $variants;

    public function __construct(
        ?InventoryRepository $inventory = null,
        ?ProductRepository $products = null,
        ?ProductVariantRepository $variants = null
    ) {
        $this->inventory = $inventory ?? new InventoryRepository();
        $this->products = $products ?? new ProductRepository();
        $this->variants = $variants ?? new ProductVariantRepository();
    }

    public function listVariants(array $filters): array
    {
        return $this->variants->paginateVariants($filters);
    }

    public function getSummary(): array
    {
        $metrics = $this->inventory->getSummaryMetrics();
        $rawVariantAlerts = $this->inventory->getAlertVariants(null);

        $variantAlerts = [];
        $grouped = [];
        $seenVariantKeys = [];
        foreach ($rawVariantAlerts as $row) {
            $pid = (int) $row['product_id'];
            $dedupKey = $pid . '|' . strtolower(trim((string) $row['colour'])) . '|' . strtolower(trim((string) $row['size']));
            if (isset($seenVariantKeys[$dedupKey])) {
                continue;
            }
            $seenVariantKeys[$dedupKey] = true;

            $current = (int) $row['current_stock'];
            $status = $current <= 0 ? 'out_of_stock' : 'low_stock';
            $row['stock_status'] = $status;
            $variantAlerts[] = $row;
            if (!isset($grouped[$pid])) {
                $grouped[$pid] = [
                    'id' => $pid,
                    'product_id' => $pid,
                    'name' => $row['product_name'],
                    'sku' => $row['sku'],
                    'image_path' => $row['image_path'],
                    'unit_short_name' => $row['unit_short_name'],
                    'category_name' => $row['category_name'],
                    'current_stock' => $current,
                    'min_stock_level' => (int) $row['min_stock_level'],
                    'stock_status' => $status,
                    'affected_count' => 0,
                    'variants' => [],
                ];
            }
            if ($status === 'out_of_stock') {
                $grouped[$pid]['stock_status'] = 'out_of_stock';
            }
            $grouped[$pid]['affected_count']++;
            $grouped[$pid]['variants'][] = [
                'id' => (int) $row['variant_id'],
                'variant_id' => (int) $row['variant_id'],
                'size' => $row['size'],
                'colour' => $row['colour'],
                'colour_hex' => $row['colour_hex'],
                'current_stock' => $current,
                'min_stock_level' => (int) $row['min_stock_level'],
                'stock_status' => $status,
            ];
        }

        return [
            'metrics' => $metrics,
            'alerts' => array_values($grouped),
            'variant_alerts' => $variantAlerts,
        ];
    }

    public function updateVariantMinStock(int $variantId, int $minStock): array
    {
        $existing = $this->variants->findById($variantId);
        if ($existing === null) {
            throw new NotFoundException('Product variant not found.');
        }
        if ($minStock < 0) {
            throw new ValidationException(['min_stock_level' => ['Minimum stock threshold cannot be negative.']]);
        }

        $this->variants->updateMinStock($variantId, $minStock);
        return $this->variants->findById($variantId) ?? $existing;
    }

    public function listMovements(array $filters): array
    {
        return $this->inventory->paginateMovements($filters);
    }

    public function createAdjustment(array $data): array
    {
        $productId = (int) $data['product_id'];
        $direction = $data['direction'];
        $qtyMilli = $this->toMilliUnits((string) $data['quantity']);

        if ($qtyMilli <= 0) {
            throw new ValidationException(['quantity' => ['Adjustment quantity must be greater than zero.']]);
        }

        return Database::transaction(function (PDO $pdo) use ($data, $productId, $direction, $qtyMilli): array {
            $product = $this->products->findByIdForUpdate($productId);
            if ($product === null) {
                throw new NotFoundException('Product not found.');
            }

            $variantId = isset($data['variant_id']) && (int) $data['variant_id'] > 0
                ? (int) $data['variant_id']
                : null;
            $variant = $variantId !== null
                ? $this->variants->findByIdForUpdate($variantId)
                : $this->variants->findDefaultForProductForUpdate($productId);

            if ($variant === null || (int) $variant['product_id'] !== $productId) {
                throw new ValidationException(['variant_id' => ['Selected product variant does not exist.']]);
            }

            $resolvedVariantId = (int) $variant['id'];
            $currentMilli = $this->toMilliUnits((string) $variant['current_stock']);
            $deltaMilli = $direction === 'increase' ? $qtyMilli : -$qtyMilli;
            $newMilli = $currentMilli + $deltaMilli;

            if ($newMilli < 0) {
                throw new ValidationException([
                    'quantity' => [
                        sprintf(
                            'Insufficient stock for %s (%s / %s). Current stock is %s; cannot decrease by %s.',
                            $product['name'],
                            $variant['size'],
                            $variant['colour'],
                            $this->fromMilliUnits($currentMilli),
                            $this->fromMilliUnits($qtyMilli)
                        ),
                    ],
                ]);
            }

            $qtyFormatted = $this->fromMilliUnits($qtyMilli);
            $deltaFormatted = $direction === 'increase'
                ? $qtyFormatted
                : '-' . $qtyFormatted;
            $newStockFormatted = $this->fromMilliUnits($newMilli);

            $adjustmentNumber = $this->generateAdjustmentNumber();
            $adjustmentId = $this->inventory->insertAdjustmentHeader([
                'adjustment_number' => $adjustmentNumber,
                'adjustment_date' => $data['adjustment_date'],
                'reason_type' => $data['reason_type'],
                'notes' => $data['notes'] ?? null,
            ]);

            $this->inventory->insertAdjustmentItem([
                'stock_adjustment_id' => $adjustmentId,
                'product_id' => $productId,
                'variant_id' => $resolvedVariantId,
                'direction' => $direction,
                'quantity' => $qtyFormatted,
                'unit_cost' => $product['cost_price'],
                'notes' => $data['notes'] ?? null,
            ]);

            $this->variants->updateStock($resolvedVariantId, $newStockFormatted);
            $this->variants->syncProductTotalStock($productId);

            $movementId = $this->inventory->insertMovement([
                'product_id' => $productId,
                'variant_id' => $resolvedVariantId,
                'movement_type' => $direction === 'increase' ? 'adjustment_in' : 'adjustment_out',
                'quantity_change' => $deltaFormatted,
                'balance_after' => $newStockFormatted,
                'unit_cost' => $product['cost_price'],
                'reference_type' => 'stock_adjustment',
                'reference_id' => $adjustmentId,
                'notes' => $data['notes'] ?? ("Stock adjustment ({$variant['size']} / {$variant['colour']}, {$data['reason_type']})"),
            ]);

            return [
                'adjustment_id' => $adjustmentId,
                'adjustment_number' => $adjustmentNumber,
                'movement_id' => $movementId,
                'product_id' => $productId,
                'previous_stock' => $this->fromMilliUnits($currentMilli),
                'quantity_change' => $deltaFormatted,
                'new_stock' => $newStockFormatted,
            ];
        });
    }

    private function toMilliUnits(string $value): int
    {
        return (int) round(((float) $value) * 1000);
    }

    private function fromMilliUnits(int $milli): string
    {
        return (string) (int) round($milli / 1000);
    }

    private function generateAdjustmentNumber(): string
    {
        return 'ADJ-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2)));
    }
}
