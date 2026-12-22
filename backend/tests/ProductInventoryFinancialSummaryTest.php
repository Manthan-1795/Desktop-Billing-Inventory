<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Models\CategoryRepository;
use App\Models\UnitRepository;
use App\Services\InventoryService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\PurchaseService;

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

$productService = new ProductService();
$inventoryService = new InventoryService();
$purchaseService = new PurchaseService();
$invoiceService = new InvoiceService();

$catId = (int) ((new CategoryRepository())->listAll()[0]['id']);
$unitId = (int) ((new UnitRepository())->listAll()[0]['id']);
$supplierId = (int) ($pdo->query('SELECT id FROM suppliers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);
$customerId = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);
$suffix = strtoupper(bin2hex(random_bytes(3)));

$createdProductIds = [];
$createdPurchaseIds = [];
$createdInvoiceIds = [];

try {
    $baseline = $productService->list(['page' => 1, 'per_page' => 12])['financial_summary'];
    $basePieces = (int) $baseline['total_pieces'];
    $baseCost = (float) $baseline['total_cost_value'];
    $baseSell = (float) $baseline['total_selling_value'];

    $prodAId = null;
    $varA1 = null;

    // 1. Common + variant-specific pricing + zero-stock variant
    $test('Calculates common, variant-specific, and zero-stock variant values accurately', function () use ($productService, $catId, $unitId, $suffix, $basePieces, $baseCost, $baseSell, &$createdProductIds, &$prodAId, &$varA1): void {
        $p = $productService->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "FIN-{$suffix}",
            'name' => "Fin Summary Kurti {$suffix}",
            'cost_price' => '700.00',
            'profit_percent' => '7.00',
            'selling_price' => '749.00',
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
            'variants' => [
                // Inherits common: 4 * 700 = 2800 cost, 4 * 749 = 2996 sell
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 4],
                // Custom variant pricing: 2 * 900 = 1800 cost, 2 * 1000 = 2000 sell
                ['size' => '38', 'colour' => 'Pink', 'opening_stock' => 2, 'cost_price' => '900.00', 'selling_price' => '1000.00', 'is_selling_price_overridden' => true],
                // Zero stock: contributes 0
                ['size' => '40', 'colour' => 'Blue', 'opening_stock' => 0],
            ],
        ]);
        $prodAId = (int) $p['id'];
        $createdProductIds[] = $prodAId;
        foreach ($p['variants'] as $v) {
            if ($v['size'] === '36') $varA1 = (int) $v['id'];
        }

        $after = $productService->list(['page' => 1, 'per_page' => 12])['financial_summary'];
        $deltaPieces = (int) $after['total_pieces'] - $basePieces;
        $deltaCost = round((float) $after['total_cost_value'] - $baseCost, 2);
        $deltaSell = round((float) $after['total_selling_value'] - $baseSell, 2);
        $expectedProfit = round((float) $after['total_selling_value'] - (float) $after['total_cost_value'], 2);

        if ($deltaPieces !== 6) throw new RuntimeException("Expected +6 pieces, got {$deltaPieces}");
        if ($deltaCost !== 4600.00) throw new RuntimeException("Expected +4600.00 cost, got {$deltaCost}");
        if ($deltaSell !== 4996.00) throw new RuntimeException("Expected +4996.00 sell, got {$deltaSell}");
        if (round((float) $after['expected_profit'], 2) !== $expectedProfit) {
            throw new RuntimeException('Expected profit does not equal selling - cost');
        }
    });

    // 2. Purchase receiving & sale & adjustment update summary
    $test('Updates summary after purchase receiving, sale, and stock adjustment', function () use ($productService, $purchaseService, $invoiceService, $inventoryService, $supplierId, $customerId, &$prodAId, &$varA1, &$createdPurchaseIds, &$createdInvoiceIds): void {
        $before = $productService->list(['page' => 1, 'per_page' => 12])['financial_summary'];
        $piecesBefore = (int) $before['total_pieces'];

        if ($supplierId > 0) {
            $pur = $purchaseService->create([
                'supplier_id' => $supplierId,
                'purchase_date' => date('Y-m-d'),
                'supply_type' => 'intra_state',
                'status' => 'received',
                'items' => [[
                    'product_id' => $prodAId,
                    'variant_id' => $varA1,
                    'quantity' => 5,
                    'unit_cost' => '700.00',
                    'discount_percent' => '0.00',
                    'gst_rate' => '12.00',
                ]],
            ]);
            $createdPurchaseIds[] = (int) $pur['id'];
            $afterPur = $productService->list(['page' => 1, 'per_page' => 12])['financial_summary'];
            if ((int) $afterPur['total_pieces'] !== $piecesBefore + 5) {
                throw new RuntimeException('Purchase did not increase total_pieces by 5');
            }
        }

        if ($customerId > 0) {
            $inv = $invoiceService->create([
                'customer_id' => $customerId,
                'invoice_date' => date('Y-m-d'),
                'supply_type' => 'intra_state',
                'status' => 'finalized',
                'items' => [[
                    'product_id' => $prodAId,
                    'variant_id' => $varA1,
                    'quantity' => 2,
                    'unit_price' => '749.00',
                    'discount_percent' => '0.00',
                    'gst_rate' => '12.00',
                ]],
            ]);
            $createdInvoiceIds[] = (int) $inv['id'];
        }

        $inventoryService->createAdjustment([
            'product_id' => $prodAId,
            'variant_id' => $varA1,
            'direction' => 'decrease',
            'quantity' => 1,
            'adjustment_date' => date('Y-m-d'),
            'reason_type' => 'audit_correction',
        ]);

        $afterAdj = $productService->list(['page' => 1, 'per_page' => 12])['financial_summary'];
        $expectedDelta = ($supplierId > 0 ? 5 : 0) - ($customerId > 0 ? 2 : 0) - 1;
        if ((int) $afterAdj['total_pieces'] !== $piecesBefore + $expectedDelta) {
            throw new RuntimeException('Summary pieces mismatch after purchase/sale/adjustment');
        }
    });

    // 3. Disabling product excludes it from summary
    $test('Disabling product excludes its inventory from summary', function () use ($productService, &$prodAId, $basePieces, $baseCost, $baseSell): void {
        $productService->setStatus($prodAId, false);
        $after = $productService->list(['page' => 1, 'per_page' => 12])['financial_summary'];
        if ((int) $after['total_pieces'] !== $basePieces) {
            throw new RuntimeException('Disabled product should be excluded from total_pieces');
        }
        if (round((float) $after['total_cost_value'], 2) !== round($baseCost, 2)) {
            throw new RuntimeException('Disabled product should be excluded from total_cost_value');
        }
        if (round((float) $after['total_selling_value'], 2) !== round($baseSell, 2)) {
            throw new RuntimeException('Disabled product should be excluded from total_selling_value');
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
    foreach ($createdProductIds as $cid) {
        $pdo->prepare('DELETE sa FROM stock_adjustments sa INNER JOIN stock_adjustment_items sai ON sai.stock_adjustment_id = sa.id WHERE sai.product_id = :id')->execute(['id' => $cid]);
        $pdo->prepare('DELETE FROM stock_movements WHERE product_id = :id')->execute(['id' => $cid]);
        $pdo->prepare('DELETE FROM products WHERE id = :id')->execute(['id' => $cid]);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
