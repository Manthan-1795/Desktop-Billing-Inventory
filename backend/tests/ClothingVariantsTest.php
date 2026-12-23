<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\ConflictException;
use App\Exceptions\ValidationException;
use App\Services\InventoryService;
use App\Services\InvoicePdfService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReportService;
use App\Services\ReturnService;

Env::load(dirname(__DIR__));

$passed = 0;
$failed = 0;

function testCase(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

$pdo = Database::connect();
$productService = new ProductService();
$inventoryService = new InventoryService();
$purchaseService = new PurchaseService();
$invoiceService = new InvoiceService();
$pdfService = new InvoicePdfService();
$returnService = new ReturnService();
$reportService = new ReportService();

$createdProductIds = [];
$createdCustomerIds = [];
$createdSupplierIds = [];
$createdPurchaseIds = [];
$createdInvoiceIds = [];
$createdSalesReturnIds = [];
$createdPurchaseReturnIds = [];
$createdAdjustmentIds = [];

try {
    $catId = (int) $pdo->query('SELECT id FROM categories WHERE is_active = 1 LIMIT 1')->fetchColumn();
    $unitId = (int) $pdo->query("SELECT id FROM units WHERE LOWER(short_name) = 'pcs' AND is_active = 1 LIMIT 1")->fetchColumn();
    $suffix = bin2hex(random_bytes(3));

    $pdo->prepare('INSERT INTO customers (name, phone, state_code, is_active) VALUES (?, ?, ?, 1)')
        ->execute(["ClothCust {$suffix}", '9810000001', '27']);
    $custId = (int) $pdo->lastInsertId();
    $createdCustomerIds[] = $custId;

    $pdo->prepare('INSERT INTO suppliers (name, phone, state_code, is_active) VALUES (?, ?, ?, 1)')
        ->execute(["ClothSupp {$suffix}", '9820000001', '27']);
    $supId = (int) $pdo->lastInsertId();
    $createdSupplierIds[] = $supId;

    // 1. Duplicate variant rejection
    testCase('Duplicate size/colour combination rejected on product creation', function () use ($productService, $catId, $unitId, $suffix): void {
        $threw = false;
        try {
            $productService->create([
                'category_id' => $catId,
                'unit_id' => $unitId,
                'sku' => 'DUP-VAR-' . $suffix,
                'name' => 'Dup Variant Kurti',
                'cost_price' => '400.00',
                'selling_price' => '799.00',
                'gst_rate' => '5.00',
                'variants' => [
                    ['size' => '36', 'colour' => 'Black', 'opening_stock' => 5],
                    ['size' => '36', 'colour' => 'Black', 'opening_stock' => 2],
                ],
            ]);
        } catch (ValidationException) {
            $threw = true;
        }
        if (!$threw) {
            throw new RuntimeException('Expected ValidationException on duplicate variant');
        }
    });

    // 2. Create clothing product with multi-size & multi-colour variants + opening stock
    $kurti = $productService->create([
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => 'KURTI-' . $suffix,
        'name' => "Women's Kurti {$suffix}",
        'cost_price' => '500.00',
        'selling_price' => '999.00',
        'gst_rate' => '5.00',
        'min_stock_level' => 3,
        'variants' => [
            ['size' => '34', 'colour' => 'Black', 'colour_hex' => '#111827', 'opening_stock' => 2],
            ['size' => '36', 'colour' => 'Black', 'colour_hex' => '#111827', 'opening_stock' => 10],
            ['size' => '36', 'colour' => 'Pink', 'colour_hex' => '#EC4899', 'opening_stock' => 0],
            ['size' => '38', 'colour' => 'Blue', 'colour_hex' => '#2563EB', 'opening_stock' => 4],
        ],
    ]);
    $createdProductIds[] = (int) $kurti['id'];

    $varMap = [];
    foreach ($kurti['variants'] as $v) {
        $varMap[$v['size'] . '|' . $v['colour']] = $v;
    }

    testCase('Product aggregate stock equals sum of variant opening stocks (16)', function () use ($kurti): void {
        if (count($kurti['variants']) !== 4) {
            throw new RuntimeException('Expected 4 variants');
        }
        if ((string) $kurti['current_stock'] !== '16') {
            throw new RuntimeException('Expected aggregate stock 16, got ' . $kurti['current_stock']);
        }
    });

    // 3. Bulk purchase across multiple variants (draft -> receive)
    $purchase = $purchaseService->create([
        'supplier_id' => $supId,
        'purchase_date' => date('Y-m-d'),
        'status' => 'draft',
        'items' => [
            ['product_id' => $kurti['id'], 'variant_id' => $varMap['34|Black']['id'], 'quantity' => 5, 'unit_cost' => '500.00'],
            ['product_id' => $kurti['id'], 'variant_id' => $varMap['36|Pink']['id'], 'quantity' => 6, 'unit_cost' => '500.00'],
        ],
    ]);
    $createdPurchaseIds[] = (int) $purchase['id'];

    testCase('Draft bulk purchase does not alter variant or product stock', function () use ($productService, $kurti): void {
        $fresh = $productService->getDetail((int) $kurti['id']);
        if ((string) $fresh['current_stock'] !== '16') {
            throw new RuntimeException('Draft purchase changed stock');
        }
    });

    $purchaseService->receiveDraft((int) $purchase['id']);

    testCase('Receiving bulk purchase increases only matching variants (34|Black -> 7, 36|Pink -> 6, total -> 27)', function () use ($productService, $kurti, $purchaseService, $purchase): void {
        $fresh = $productService->getDetail((int) $kurti['id']);
        if ((string) $fresh['current_stock'] !== '27') {
            throw new RuntimeException('Expected total 27, got ' . $fresh['current_stock']);
        }
        $byCombo = [];
        foreach ($fresh['variants'] as $v) {
            $byCombo[$v['size'] . '|' . $v['colour']] = (string) $v['current_stock'];
        }
        if ($byCombo['34|Black'] !== '7' || $byCombo['36|Pink'] !== '6' || $byCombo['36|Black'] !== '10') {
            throw new RuntimeException('Unexpected variant stock after receive: ' . json_encode($byCombo));
        }

        // Duplicate receive blocked
        $threw = false;
        try {
            $purchaseService->receiveDraft((int) $purchase['id']);
        } catch (ConflictException) {
            $threw = true;
        }
        if (!$threw) {
            throw new RuntimeException('Expected 409 Conflict on duplicate receive');
        }
    });

    // 4. Insufficient variant stock rejected even though product total stock is high (27 > 8)
    testCase('Insufficient variant stock rejected even when total product stock is sufficient', function () use ($invoiceService, $custId, $kurti, $varMap, &$createdInvoiceIds): void {
        $threw = false;
        $inv = $invoiceService->create([
            'customer_id' => $custId,
            'invoice_date' => date('Y-m-d'),
            'status' => 'draft',
            'items' => [
                ['product_id' => $kurti['id'], 'variant_id' => $varMap['36|Pink']['id'], 'quantity' => 8, 'unit_price' => '999.00'],
            ],
        ]);
        $createdInvoiceIds[] = (int) $inv['id'];
        try {
            $invoiceService->finalizeDraft((int) $inv['id']);
        } catch (ValidationException) {
            $threw = true;
        }
        if (!$threw) {
            throw new RuntimeException('Expected ValidationException for insufficient variant stock');
        }
    });

    // 5. Sales invoice finalization deducts only selected variant + renders size/colour in PDF HTML
    $saleInv = $invoiceService->create([
        'customer_id' => $custId,
        'invoice_date' => date('Y-m-d'),
        'status' => 'finalized',
        'items' => [
            ['product_id' => $kurti['id'], 'variant_id' => $varMap['36|Black']['id'], 'quantity' => 3, 'unit_price' => '999.00'],
        ],
    ]);
    $createdInvoiceIds[] = (int) $saleInv['id'];

    testCase('Finalized sale deducts exact variant (36|Black -> 7) and renders Size/Colour in print HTML', function () use ($productService, $kurti, $pdfService, $saleInv): void {
        $fresh = $productService->getDetail((int) $kurti['id']);
        if ((string) $fresh['current_stock'] !== '24') {
            throw new RuntimeException('Expected total 24, got ' . $fresh['current_stock']);
        }
        $byCombo = [];
        foreach ($fresh['variants'] as $v) {
            $byCombo[$v['size'] . '|' . $v['colour']] = (string) $v['current_stock'];
        }
        if ($byCombo['36|Black'] !== '7') {
            throw new RuntimeException('Expected 36|Black = 7, got ' . $byCombo['36|Black']);
        }
        $html = $pdfService->renderHtml((int) $saleInv['id']);
        if (!str_contains($html, 'Size: 36') || !str_contains($html, 'Colour: Black')) {
            throw new RuntimeException('Expected Size: 36 and Colour: Black in invoice HTML');
        }
    });

    // 6. Sales return & Purchase return affect exact original variants
    $saleItemId = (int) $saleInv['items'][0]['id'];
    $sret = $returnService->createSalesReturn([
        'invoice_id' => (int) $saleInv['id'],
        'return_date' => date('Y-m-d'),
        'reason' => 'Size exchange',
        'items' => [['invoice_item_id' => $saleItemId, 'quantity' => 1, 'restock' => true]],
    ]);
    $createdSalesReturnIds[] = (int) $sret['id'];

    $purDetail = $purchaseService->getDetail((int) $purchase['id']);
    $purItemId = (int) $purDetail['items'][0]['id']; // 34|Black
    $pret = $returnService->createPurchaseReturn([
        'purchase_id' => (int) $purchase['id'],
        'return_date' => date('Y-m-d'),
        'reason' => 'Stitching defect',
        'items' => [['purchase_item_id' => $purItemId, 'quantity' => 2]],
    ]);
    $createdPurchaseReturnIds[] = (int) $pret['id'];

    testCase('Sales return & purchase return update exact original variants (36|Black -> 8, 34|Black -> 5)', function () use ($productService, $kurti): void {
        $fresh = $productService->getDetail((int) $kurti['id']);
        $byCombo = [];
        foreach ($fresh['variants'] as $v) {
            $byCombo[$v['size'] . '|' . $v['colour']] = (string) $v['current_stock'];
        }
        if ($byCombo['36|Black'] !== '8' || $byCombo['34|Black'] !== '5') {
            throw new RuntimeException('Unexpected variant stocks after returns: ' . json_encode($byCombo));
        }
    });

    // 7. Variant-level stock adjustment & Inventory variants/report endpoints
    $adj = $inventoryService->createAdjustment([
        'product_id' => (int) $kurti['id'],
        'variant_id' => (int) $varMap['38|Blue']['id'],
        'direction' => 'decrease',
        'quantity' => 2,
        'adjustment_date' => date('Y-m-d'),
        'reason_type' => 'damage',
    ]);
    $createdAdjustmentIds[] = (int) $adj['adjustment_id'];

    testCase('Variant stock adjustment updates 38|Blue -> 2 and appears in inventory variants & report', function () use ($inventoryService, $reportService, $kurti): void {
        $varList = $inventoryService->listVariants(['product_id' => (int) $kurti['id']]);
        $blue38 = null;
        foreach ($varList['items'] as $v) {
            if ($v['size'] === '38' && $v['colour'] === 'Blue') {
                $blue38 = $v;
            }
        }
        if ($blue38 === null || (string) $blue38['current_stock'] !== '2') {
            throw new RuntimeException('Expected 38|Blue = 2 in inventory variants');
        }
        $invReport = $reportService->inventoryReport([]);
        if (!isset($invReport['variant_items']) || !is_array($invReport['variant_items'])) {
            throw new RuntimeException('Expected variant_items in inventory report');
        }
    });
} finally {
    // Clean up test fixtures safely
    foreach ($createdSalesReturnIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE reference_type = 'sales_return' AND reference_id = {$id}");
        $pdo->exec("DELETE FROM sales_returns WHERE id = {$id}");
    }
    foreach ($createdPurchaseReturnIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE reference_type = 'purchase_return' AND reference_id = {$id}");
        $pdo->exec("DELETE FROM purchase_returns WHERE id = {$id}");
    }
    foreach ($createdAdjustmentIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE reference_type = 'stock_adjustment' AND reference_id = {$id}");
        $pdo->exec("DELETE FROM stock_adjustments WHERE id = {$id}");
    }
    foreach ($createdInvoiceIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE reference_type = 'invoice' AND reference_id = {$id}");
        $pdo->exec("DELETE FROM invoices WHERE id = {$id}");
    }
    foreach ($createdPurchaseIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE reference_type = 'purchase' AND reference_id = {$id}");
        $pdo->exec("DELETE FROM purchases WHERE id = {$id}");
    }
    foreach ($createdProductIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE product_id = {$id}");
        $pdo->exec("DELETE FROM products WHERE id = {$id}");
    }
    foreach ($createdCustomerIds as $id) {
        $pdo->exec("DELETE FROM customers WHERE id = {$id}");
    }
    foreach ($createdSupplierIds as $id) {
        $pdo->exec("DELETE FROM suppliers WHERE id = {$id}");
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
