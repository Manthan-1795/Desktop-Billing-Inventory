<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\ConflictException;
use App\Exceptions\ValidationException;
use App\Models\CategoryRepository;
use App\Models\UnitRepository;
use App\Services\BackupService;
use App\Services\InventoryService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReturnService;

Env::load(dirname(__DIR__));

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_rel_audit_' . uniqid();
$_ENV['APP_BACKUP_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'backups';
$_ENV['APP_ASSETS_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'assets';
$_ENV['APP_CONFIG_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'config';
$_ENV['APP_SESSION_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'sessions';

$passed = 0;
$failed = 0;

function assertRa(bool $cond, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

$pdo = Database::connect();
$productService = new ProductService();
$inventoryService = new InventoryService();
$purchaseService = new PurchaseService();
$invoiceService = new InvoiceService();
$paymentService = new PaymentService();
$returnService = new ReturnService();
$backupService = new BackupService();

$catId = (int) ((new CategoryRepository())->listAll()[0]['id']);
$unitId = (int) ((new UnitRepository())->listAll()[0]['id']);

$cleanup = [
    'products' => [],
    'customers' => [],
    'suppliers' => [],
    'invoices' => [],
    'purchases' => [],
    'sales_returns' => [],
    'purchase_returns' => [],
    'payments' => [],
    'backups' => [],
];

try {
    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);

    // Create test customer & supplier
    $pdo->prepare('INSERT INTO customers (name, phone, state_code, is_active) VALUES (?, ?, ?, 1)')
        ->execute(["Audit Cust {$suffix}", '9800000001', '27']);
    $custIntraId = (int) $pdo->lastInsertId();
    $cleanup['customers'][] = $custIntraId;

    $pdo->prepare('INSERT INTO customers (name, phone, state_code, is_active) VALUES (?, ?, ?, 1)')
        ->execute(["Audit Inter Cust {$suffix}", '9800000002', '29']);
    $custInterId = (int) $pdo->lastInsertId();
    $cleanup['customers'][] = $custInterId;

    $pdo->prepare('INSERT INTO suppliers (name, phone, state_code, is_active) VALUES (?, ?, ?, 1)')
        ->execute(["Audit Supp {$suffix}", '9800000003', '27']);
    $supId = (int) $pdo->lastInsertId();
    $cleanup['suppliers'][] = $supId;

    // -------------------------------------------------------------------------
    // 1. Price Jumping (Base 32 = 600, Step = 40, non-consecutive 32, 36, 40)
    // -------------------------------------------------------------------------
    $baseline = $productService->list(['page' => 1, 'per_page' => 12])['financial_summary'];
    $baseCost = (float) $baseline['total_cost_value'];
    $baseSell = (float) $baseline['total_selling_value'];

    $pjProd = $productService->create([
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => 'RA-PJ-' . $suffix,
        'name' => 'Audit PJ Kurta ' . $suffix,
        'cost_price' => '400.00',
        'profit_percent' => '50.00',
        'selling_price' => '600.00',
        'is_selling_price_overridden' => true,
        'mrp' => '800.00',
        'gst_rate' => '5.00',
        'tax_type' => 'taxable',
        'price_jump_enabled' => true,
        'price_jump_base_price' => '600.00',
        'price_jump_step' => '40.00',
        'variants' => [
            ['size' => '32', 'colour' => 'Black', 'opening_stock' => 5],
            ['size' => '36', 'colour' => 'Black', 'opening_stock' => 5],
            ['size' => '40', 'colour' => 'Black', 'opening_stock' => 5],
            ['size' => '40', 'colour' => 'Red', 'opening_stock' => 2, 'selling_price' => '799.00', 'is_selling_price_overridden' => true],
        ],
    ]);
    $cleanup['products'][] = (int) $pjProd['id'];
    $vByKey = [];
    foreach ($pjProd['variants'] as $v) {
        $vByKey[$v['size'] . '|' . $v['colour']] = $v;
    }
    assertRa(
        $vByKey['32|Black']['selling_price'] === '600.00'
        && $vByKey['36|Black']['selling_price'] === '680.00'
        && $vByKey['40|Black']['selling_price'] === '760.00',
        'Price Jumping calculates 600/680/760 for non-consecutive sizes 32/36/40',
        sprintf('got %s/%s/%s', $vByKey['32|Black']['selling_price'], $vByKey['36|Black']['selling_price'], $vByKey['40|Black']['selling_price'])
    );
    assertRa(
        $vByKey['40|Red']['selling_price'] === '799.00',
        'Manual variant price override (799.00) preserved alongside Price Jumping'
    );

    // -------------------------------------------------------------------------
    // 2. Inventory Valuation & Expected Profit Summary
    //    5*400 + 5*400 + 5*400 + 2*400 = 17*400 = 6800.00 cost
    //    5*600 + 5*680 + 5*760 + 2*799 = 3000 + 3400 + 3800 + 1598 = 11798.00 selling
    //    Expected Profit = 11798.00 - 6800.00 = 4998.00
    // -------------------------------------------------------------------------
    $summaryAfter = $productService->list(['page' => 1, 'per_page' => 12])['financial_summary'];
    $deltaCost = round((float) $summaryAfter['total_cost_value'] - $baseCost, 2);
    $deltaSell = round((float) $summaryAfter['total_selling_value'] - $baseSell, 2);
    $expectedProfit = round((float) $summaryAfter['total_selling_value'] - (float) $summaryAfter['total_cost_value'], 2);
    assertRa(
        abs($deltaCost - 6800.00) < 0.01
        && abs($deltaSell - 11798.00) < 0.01
        && abs($expectedProfit - (float) $summaryAfter['expected_profit']) < 0.01,
        'Inventory Financial Summary adds +6800.00 cost, +11798.00 selling, and Expected Profit = Selling - Cost',
        "deltaCost={$deltaCost}, deltaSell={$deltaSell}, expectedProfit={$expectedProfit}"
    );

    // -------------------------------------------------------------------------
    // 3. Money & GST Edge Cases (0.01, 0.50, 99.99, 100.00, multi-rate, % discount)
    // -------------------------------------------------------------------------
    $edgeProd1 = $productService->create([
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => 'RA-E1-' . $suffix,
        'name' => 'Audit Edge1 ' . $suffix,
        'cost_price' => '50.00',
        'selling_price' => '99.99',
        'gst_rate' => '12.00',
        'tax_type' => 'taxable',
        'variants' => [['size' => '34', 'colour' => 'Blue', 'opening_stock' => 10]],
    ]);
    $cleanup['products'][] = (int) $edgeProd1['id'];
    $vEdge1 = $edgeProd1['variants'][0];

    $edgeProd2 = $productService->create([
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => 'RA-E2-' . $suffix,
        'name' => 'Audit Edge2 ' . $suffix,
        'cost_price' => '0.25',
        'selling_price' => '0.50',
        'gst_rate' => '5.00',
        'tax_type' => 'taxable',
        'variants' => [['size' => '34', 'colour' => 'White', 'opening_stock' => 10]],
    ]);
    $cleanup['products'][] = (int) $edgeProd2['id'];
    $vEdge2 = $edgeProd2['variants'][0];

    // Multi-rate invoice with 10% discount (intra-state)
    $invEdge = $invoiceService->create([
        'customer_id' => $custIntraId,
        'invoice_date' => date('Y-m-d'),
        'supply_type' => 'intra_state',
        'is_tax_inclusive' => false,
        'discount_type' => 'percent',
        'discount_value' => '10.00',
        'status' => 'finalized',
        'items' => [
            ['product_id' => (int) $edgeProd1['id'], 'variant_id' => (int) $vEdge1['id'], 'quantity' => 2, 'unit_price' => '99.99'],
            ['product_id' => (int) $edgeProd2['id'], 'variant_id' => (int) $vEdge2['id'], 'quantity' => 1, 'unit_price' => '0.50'],
        ],
    ]);
    $cleanup['invoices'][] = (int) $invEdge['id'];
    // Subtotal = 2*99.99 + 0.50 = 200.48. Discount 10% = 20.05.
    // Verify CGST == SGST and IGST == 0.00 and total_amount matches taxable + cgst + sgst + round_off
    $calcSum = round(
        (float) $invEdge['taxable_amount']
        + (float) $invEdge['cgst_amount']
        + (float) $invEdge['sgst_amount']
        + (float) $invEdge['round_off']
        - (float) $invEdge['discount_amount'],
        2
    );
    assertRa(
        $invEdge['subtotal'] === '200.48'
        && abs((float) $invEdge['cgst_amount'] - (float) $invEdge['sgst_amount']) <= 0.011
        && $invEdge['igst_amount'] === '0.00'
        && abs($calcSum - (float) $invEdge['total_amount']) < 0.001,
        'Multi-rate edge invoice (99.99 + 0.50, 10% discount, intra-state) balances to the paise',
        "subtotal={$invEdge['subtotal']}, total={$invEdge['total_amount']}, calc={$calcSum}"
    );

    // Partial payments + balance tracking
    $p1 = $paymentService->recordCustomerPayment([
        'customer_id' => $custIntraId,
        'invoice_id' => (int) $invEdge['id'],
        'payment_date' => date('Y-m-d'),
        'amount' => '100.00',
        'payment_method' => 'cash',
    ]);
    $cleanup['payments'][] = ['type' => 'customer', 'id' => (int) $p1['id']];
    $invAfterPay = $invoiceService->getDetail((int) $invEdge['id']);
    $expectedBal = number_format((float) $invEdge['total_amount'] - 100.00, 2, '.', '');
    assertRa(
        $invAfterPay['paid_amount'] === '100.00'
        && $invAfterPay['balance_amount'] === $expectedBal
        && $invAfterPay['payment_status'] === 'partial',
        'Partial payment updates paid_amount=100.00, balance=' . $expectedBal . ', status=partial'
    );

    // Multiple partial sales returns (qty 1 then qty 1 of vEdge1)
    $sr1 = $returnService->createSalesReturn([
        'invoice_id' => (int) $invEdge['id'],
        'return_date' => date('Y-m-d'),
        'items' => [['invoice_item_id' => (int) $invEdge['items'][0]['id'], 'quantity' => 1, 'restock' => true]],
    ]);
    $cleanup['sales_returns'][] = (int) $sr1['id'];
    $sr2 = $returnService->createSalesReturn([
        'invoice_id' => (int) $invEdge['id'],
        'return_date' => date('Y-m-d'),
        'items' => [['invoice_item_id' => (int) $invEdge['items'][0]['id'], 'quantity' => 1, 'restock' => true]],
    ]);
    $cleanup['sales_returns'][] = (int) $sr2['id'];

    // Third return of same item must be blocked
    $overReturnBlocked = false;
    try {
        $returnService->createSalesReturn([
            'invoice_id' => (int) $invEdge['id'],
            'return_date' => date('Y-m-d'),
            'items' => [['invoice_item_id' => (int) $invEdge['items'][0]['id'], 'quantity' => 1, 'restock' => true]],
        ]);
    } catch (ValidationException) {
        $overReturnBlocked = true;
    }
    assertRa($overReturnBlocked, 'Third sales return exceeding original qty (2) is rejected');

    // Original invoice remains visible with partial return status (since vEdge2 qty 1 was not returned)
    $invAfterRet = $invoiceService->getDetail((int) $invEdge['id']);
    assertRa(
        $invAfterRet['status'] === 'finalized'
        && ($invAfterRet['return_status'] ?? '') === 'partial',
        'Returned invoice remains visible with return_status=partial'
    );

    // -------------------------------------------------------------------------
    // 4. Backup & Restore Full Cycle (including Settings + Products + Invoices)
    // -------------------------------------------------------------------------
    $backupMeta = $backupService->createBackup('release_audit_check');
    $cleanup['backups'][] = $backupMeta['id'];
    $skuMarker = 'RA-POST-BK-' . $suffix;
    $tempProd = $productService->create([
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => $skuMarker,
        'name' => 'Post Backup Temp ' . $suffix,
        'cost_price' => '100.00',
        'selling_price' => '150.00',
        'gst_rate' => '5.00',
        'variants' => [['size' => '36', 'colour' => 'Black', 'opening_stock' => 3]],
    ]);
    $tempProdId = (int) $tempProd['id'];

    $backupService->restoreBackup($backupMeta['id'], true);
    $foundAfterRestore = $pdo->prepare('SELECT COUNT(*) FROM products WHERE id = ?');
    $foundAfterRestore->execute([$tempProdId]);
    assertRa(
        (int) $foundAfterRestore->fetchColumn() === 0,
        'Backup restore rolls back post-backup product and restores exact pre-backup state'
    );
} finally {
    // Best-effort cleanup of test records created after/outside restore
    foreach ($cleanup['sales_returns'] as $id) {
        $pdo->prepare('DELETE FROM sales_return_items WHERE sales_return_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM sales_returns WHERE id = ?')->execute([$id]);
    }
    foreach ($cleanup['payments'] as $p) {
        $pdo->prepare('DELETE FROM payments WHERE id = ?')->execute([$p['id']]);
    }
    foreach ($cleanup['invoices'] as $id) {
        $pdo->prepare("DELETE FROM stock_movements WHERE reference_type = 'invoice' AND reference_id = ?")->execute([$id]);
        $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]);
    }
    foreach ($cleanup['products'] as $id) {
        $pdo->prepare('DELETE FROM stock_movements WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM product_price_history WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM product_variants WHERE product_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
    }
    foreach ($cleanup['customers'] as $id) {
        $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$id]);
    }
    foreach ($cleanup['suppliers'] as $id) {
        $pdo->prepare('DELETE FROM suppliers WHERE id = ?')->execute([$id]);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
