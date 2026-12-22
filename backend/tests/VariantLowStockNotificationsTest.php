<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\ValidationException;
use App\Models\CategoryRepository;
use App\Models\CustomerRepository;
use App\Models\SupplierRepository;
use App\Models\UnitRepository;
use App\Services\DashboardService;
use App\Services\InventoryService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReturnService;

Env::load(dirname(__DIR__));
$pdo = Database::connect();

$passed = 0;
$failed = 0;
$test = static function (string $name, callable $fn) use (&$passed, &$failed): void {
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
};

$assertEq = static function (mixed $expected, mixed $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        throw new RuntimeException(($msg !== '' ? $msg . ' — ' : '') . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$productService = new ProductService();
$inventoryService = new InventoryService();
$purchaseService = new PurchaseService();
$invoiceService = new InvoiceService();
$returnService = new ReturnService();
$dashboardService = new DashboardService();

$catId = (int) ((new CategoryRepository())->listAll()[0]['id']);
$unitId = (int) ((new UnitRepository())->listAll()[0]['id']);
$supplierId = (int) ($pdo->query('SELECT id FROM suppliers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);
$customerId = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);
$suffix = strtoupper(bin2hex(random_bytes(3)));

$createdProductId = null;
$createdPurchaseIds = [];
$createdInvoiceIds = [];

try {
    $v36 = null;
    $v38 = null;
    $v40 = null;
    $v42 = null;

    // 1 & 2. Sufficient aggregate stock, but 2 variants are low
    $test('Detects multiple low-stock variants grouped under product even when total stock is sufficient', function () use ($productService, $inventoryService, $catId, $unitId, $suffix, &$createdProductId, &$v36, &$v38, &$v40, &$v42, $assertEq): void {
        $created = $productService->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "P18-{$suffix}",
            'name' => "Phase 18 Anarkali {$suffix}",
            'cost_price' => '700.00',
            'profit_percent' => '7.00',
            'selling_price' => '749.00',
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 5,
            'variants' => [
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 2, 'min_stock_level' => 5],
                ['size' => '38', 'colour' => 'Pink', 'opening_stock' => 1, 'min_stock_level' => 5],
                ['size' => '40', 'colour' => 'Blue', 'opening_stock' => 3, 'min_stock_level' => 2],
                ['size' => '42', 'colour' => 'Black', 'opening_stock' => 10, 'min_stock_level' => 5],
            ],
        ]);
        $createdProductId = (int) $created['id'];
        $assertEq(16, (int) $created['current_stock'], 'Aggregate stock = 16');

        foreach ($created['variants'] as $v) {
            if ($v['size'] === '36') $v36 = (int) $v['id'];
            if ($v['size'] === '38') $v38 = (int) $v['id'];
            if ($v['size'] === '40') $v40 = (int) $v['id'];
            if ($v['size'] === '42') $v42 = (int) $v['id'];
        }

        $summary = $inventoryService->getSummary();
        $group = null;
        $matches = 0;
        foreach ($summary['alerts'] as $g) {
            if ((int) $g['product_id'] === $createdProductId) {
                $group = $g;
                $matches++;
            }
        }
        $assertEq(1, $matches, 'Product appears once in grouped alerts');
        $assertEq(2, count($group['variants']), 'Exactly 2 variants (36 Black, 38 Pink) require attention');
    });

    // 3. Per-variant minimum threshold update & validation
    $test('Different variants support independent minimum stock thresholds and reject negative values', function () use ($inventoryService, &$v40, &$createdProductId, $assertEq): void {
        $rejected = false;
        try {
            $inventoryService->updateVariantMinStock($v40, -1);
        } catch (ValidationException) {
            $rejected = true;
        }
        if (!$rejected) {
            throw new RuntimeException('Negative min_stock_level should be rejected');
        }

        $inventoryService->updateVariantMinStock($v40, 8);
        $summary = $inventoryService->getSummary();
        $group = null;
        foreach ($summary['alerts'] as $g) {
            if ((int) $g['product_id'] === $createdProductId) {
                $group = $g;
            }
        }
        $assertEq(3, count($group['variants']), 'Now 3 variants (36, 38, 40) are low');
    });

    // 4. Variant reaches zero stock -> Out of Stock
    $test('Manual stock adjustment to zero classifies variant as Out of Stock', function () use ($inventoryService, &$createdProductId, &$v38, $assertEq): void {
        $inventoryService->createAdjustment([
            'product_id' => $createdProductId,
            'variant_id' => $v38,
            'direction' => 'decrease',
            'quantity' => 1,
            'adjustment_date' => date('Y-m-d'),
            'reason_type' => 'audit_correction',
            'notes' => 'Test zero stock',
        ]);
        $summary = $inventoryService->getSummary();
        foreach ($summary['alerts'] as $g) {
            if ((int) $g['product_id'] === $createdProductId) {
                $assertEq('out_of_stock', $g['stock_status']);
                foreach ($g['variants'] as $v) {
                    if ((int) $v['variant_id'] === $v38) {
                        $assertEq('out_of_stock', $v['stock_status']);
                        $assertEq(0, (int) $v['current_stock']);
                    }
                }
            }
        }
    });

    // 5. Purchase replenishes low-stock variant -> clears alert for that variant
    $test('Receiving purchase replenishes variant above min and clears its alert', function () use ($purchaseService, $inventoryService, $supplierId, &$createdProductId, &$v36, &$createdPurchaseIds, $assertEq): void {
        if ($supplierId <= 0) {
            return;
        }
        $pur = $purchaseService->create([
            'supplier_id' => $supplierId,
            'purchase_date' => date('Y-m-d'),
            'supply_type' => 'intra_state',
            'status' => 'received',
            'items' => [
                [
                    'product_id' => $createdProductId,
                    'variant_id' => $v36,
                    'quantity' => 10,
                    'unit_cost' => '700.00',
                    'discount_percent' => '0.00',
                    'gst_rate' => '12.00',
                ],
            ],
        ]);
        $createdPurchaseIds[] = (int) $pur['id'];

        $summary = $inventoryService->getSummary();
        foreach ($summary['alerts'] as $g) {
            if ((int) $g['product_id'] === $createdProductId) {
                $assertEq(2, count($g['variants']), '36 Black replenished (12 > 5), 2 variants remain');
                foreach ($g['variants'] as $v) {
                    if ((int) $v['variant_id'] === $v36) {
                        throw new RuntimeException('Replenished variant 36 Black should no longer be in alerts');
                    }
                }
            }
        }
    });

    // 6 & 7. Sales causes variant 42 to become low, sales return replenishes it
    $test('Finalizing sale triggers low-stock alert for variant 42 and sales return clears it', function () use ($invoiceService, $returnService, $inventoryService, $customerId, &$createdProductId, &$v42, &$createdInvoiceIds, $assertEq): void {
        if ($customerId <= 0) {
            return;
        }
        $inv = $invoiceService->create([
            'customer_id' => $customerId,
            'invoice_date' => date('Y-m-d'),
            'supply_type' => 'intra_state',
            'status' => 'finalized',
            'items' => [
                [
                    'product_id' => $createdProductId,
                    'variant_id' => $v42,
                    'quantity' => 7,
                    'unit_price' => '749.00',
                    'discount_percent' => '0.00',
                    'gst_rate' => '12.00',
                ],
            ],
        ]);
        $invId = (int) $inv['id'];
        $createdInvoiceIds[] = $invId;
        $invItemId = (int) $inv['items'][0]['id'];

        // 42 Black now has 10 - 7 = 3 <= min 5 -> Low Stock!
        $summary = $inventoryService->getSummary();
        $found42 = false;
        foreach ($summary['alerts'] as $g) {
            if ((int) $g['product_id'] === $createdProductId) {
                foreach ($g['variants'] as $v) {
                    if ((int) $v['variant_id'] === $v42) {
                        $found42 = true;
                        $assertEq(3, (int) $v['current_stock']);
                        $assertEq('low_stock', $v['stock_status']);
                    }
                }
            }
        }
        if (!$found42) {
            throw new RuntimeException('Expected variant 42 Black to appear in low-stock alerts after sale');
        }

        // Restock via sales return -> 3 + 5 = 8 > min 5 -> clears alert
        $ret = $returnService->createSalesReturn([
            'invoice_id' => $invId,
            'return_date' => date('Y-m-d'),
            'reason' => 'Size exchange',
            'items' => [
                [
                    'invoice_item_id' => $invItemId,
                    'quantity' => 5,
                    'restock' => true,
                ],
            ],
        ]);
        $retId = (int) $ret['id'];

        $summaryAfter = $inventoryService->getSummary();
        foreach ($summaryAfter['alerts'] as $g) {
            if ((int) $g['product_id'] === $createdProductId) {
                foreach ($g['variants'] as $v) {
                    if ((int) $v['variant_id'] === $v42) {
                        throw new RuntimeException('Variant 42 Black should clear after restocking return');
                    }
                }
            }
        }

        // Clean up sales return inside test so invoice cleanup is clean
        $pdo = Database::connect();
        $pdo->prepare('DELETE FROM stock_movements WHERE reference_type = "sales_return" AND reference_id = :id')->execute(['id' => $retId]);
        $pdo->prepare('DELETE FROM sales_returns WHERE id = :id')->execute(['id' => $retId]);
    });

    // 8. Dashboard reflects variant-level counts
    $test('Dashboard summary exposes variant-level low_stock_variant_count and out_of_stock_variant_count', function () use ($dashboardService): void {
        $dash = $dashboardService->getDashboardData('7d');
        if (!array_key_exists('low_stock_variant_count', $dash['summary']) || !array_key_exists('out_of_stock_variant_count', $dash['summary'])) {
            throw new RuntimeException('Dashboard summary missing variant alert counts');
        }
    });

    // 9. Disabled product does not create stale alerts
    $test('Disabling product removes its variants from active stock alerts', function () use ($productService, $inventoryService, &$createdProductId): void {
        $productService->setStatus($createdProductId, false);
        $summary = $inventoryService->getSummary();
        foreach ($summary['alerts'] as $g) {
            if ((int) $g['product_id'] === $createdProductId) {
                throw new RuntimeException('Disabled product should not appear in stock alerts');
            }
        }
    });

    // 10. Exact 1-alert-per-(product, colour, size) rule and cross-screen consistency
    $test('Counts exactly one alert per affected (product, colour, size) variant regardless of shortage qty', function () use ($productService, $inventoryService, $dashboardService, $pdo, $catId, $unitId): void {
        $beforeSum = $inventoryService->getSummary();
        $beforeLow = (int) $beforeSum['metrics']['low_stock_count'];
        $beforeOut = (int) $beforeSum['metrics']['out_of_stock_count'];

        $p = $productService->create([
            'name' => 'Alert Count Rule Dress ' . uniqid(),
            'sku' => 'ACR-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => 500,
            'selling_price' => 750,
            'gst_rate' => 12,
            'tax_type' => 'taxable',
            'min_stock_level' => 5,
            'is_active' => 1,
            'variants' => [
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 2, 'min_stock_level' => 5], // 1 low
                ['size' => '38', 'colour' => 'Black', 'opening_stock' => 3, 'min_stock_level' => 5], // 1 low
                ['size' => '36', 'colour' => 'Red', 'opening_stock' => 0, 'min_stock_level' => 5],   // 1 out
                ['size' => '40', 'colour' => 'Blue', 'opening_stock' => 8, 'min_stock_level' => 5],  // 0 healthy
            ],
        ]);
        $pid = (int) $p['id'];

        try {
            $sum = $inventoryService->getSummary();
            $dash = $dashboardService->getDashboardData('7d');

            $deltaLow = (int) $sum['metrics']['low_stock_count'] - $beforeLow;
            $deltaOut = (int) $sum['metrics']['out_of_stock_count'] - $beforeOut;
            if ($deltaLow !== 2 || $deltaOut !== 1) {
                throw new RuntimeException("Expected +2 low and +1 out alerts (3 total), got +{$deltaLow} low and +{$deltaOut} out");
            }
            if ((int) $dash['summary']['low_stock_variant_count'] !== (int) $sum['metrics']['low_stock_count']
                || (int) $dash['summary']['out_of_stock_variant_count'] !== (int) $sum['metrics']['out_of_stock_count']) {
                throw new RuntimeException('Dashboard variant alert counts do not match Inventory metrics');
            }

            $group = null;
            foreach ($sum['alerts'] as $g) {
                if ((int) $g['product_id'] === $pid) {
                    $group = $g;
                    break;
                }
            }
            if ($group === null || count($group['variants']) !== 3 || (int) $group['affected_count'] !== 3) {
                throw new RuntimeException('Expected exactly 3 grouped variant alerts for the 3 affected combinations');
            }

            // Repeated stock update on Black|36 (2 -> 1) must still produce 1 alert, total 3
            $vBlack36 = null;
            foreach ($group['variants'] as $v) {
                if ($v['colour'] === 'Black' && $v['size'] === '36') {
                    $vBlack36 = (int) $v['variant_id'];
                    break;
                }
            }
            $inventoryService->createAdjustment([
                'product_id' => $pid,
                'variant_id' => $vBlack36,
                'direction' => 'decrease',
                'quantity' => 1,
                'adjustment_date' => date('Y-m-d'),
                'reason_type' => 'audit_correction',
                'notes' => 'Repeat update check',
            ]);
            $sumAfterRepeat = $inventoryService->getSummary();
            if ((int) $sumAfterRepeat['metrics']['low_stock_count'] - $beforeLow !== 2
                || (int) $sumAfterRepeat['metrics']['out_of_stock_count'] - $beforeOut !== 1) {
                throw new RuntimeException('Repeated stock update created duplicate alert count');
            }

            // Replenishing Black|36 (1 -> 10 > min 5) resolves its alert (leaves 2 alerts)
            $inventoryService->createAdjustment([
                'product_id' => $pid,
                'variant_id' => $vBlack36,
                'direction' => 'increase',
                'quantity' => 9,
                'adjustment_date' => date('Y-m-d'),
                'reason_type' => 'audit_correction',
                'notes' => 'Resolve alert check',
            ]);
            $sumResolved = $inventoryService->getSummary();
            if ((int) $sumResolved['metrics']['low_stock_count'] - $beforeLow !== 1
                || (int) $sumResolved['metrics']['out_of_stock_count'] - $beforeOut !== 1) {
                throw new RuntimeException('Replenishing variant did not resolve its alert cleanly');
            }
        } finally {
            $pdo->prepare('DELETE sa FROM stock_adjustments sa INNER JOIN stock_adjustment_items sai ON sai.stock_adjustment_id = sa.id WHERE sai.product_id = :id')->execute(['id' => $pid]);
            $pdo->prepare('DELETE FROM stock_movements WHERE product_id = :id')->execute(['id' => $pid]);
            $pdo->prepare('DELETE FROM products WHERE id = :id')->execute(['id' => $pid]);
        }
    });
} finally {
    foreach ($createdInvoiceIds as $iid) {
        $pdo->prepare('DELETE FROM stock_movements WHERE reference_type = "invoice" AND reference_id = :id')->execute(['id' => $iid]);
        $pdo->prepare('DELETE FROM invoices WHERE id = :id')->execute(['id' => $iid]);
    }
    foreach ($createdPurchaseIds as $pid) {
        $pdo->prepare('DELETE FROM stock_movements WHERE reference_type = "purchase" AND reference_id = :id')->execute(['id' => $pid]);
        $pdo->prepare('DELETE FROM purchases WHERE id = :id')->execute(['id' => $pid]);
    }
    if ($createdProductId !== null) {
        $pdo->prepare('DELETE sa FROM stock_adjustments sa INNER JOIN stock_adjustment_items sai ON sai.stock_adjustment_id = sa.id WHERE sai.product_id = :id')->execute(['id' => $createdProductId]);
        $pdo->prepare('DELETE FROM stock_movements WHERE product_id = :id')->execute(['id' => $createdProductId]);
        $pdo->prepare('DELETE FROM products WHERE id = :id')->execute(['id' => $createdProductId]);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
