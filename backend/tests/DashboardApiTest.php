<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\DashboardController;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Services\DashboardService;

Env::load(dirname(__DIR__));

final class TestRollbackSentinel extends RuntimeException
{
}

$passed = 0;
$failed = 0;

function assertDash(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

$service = new DashboardService();

// 1. Empty database verification
$empty7d = $service->getDashboardData('7d');
assertDash($empty7d['summary']['today_sales'] === '0.00', 'Empty DB: today_sales is 0.00');
assertDash($empty7d['summary']['today_invoice_count'] === 0, 'Empty DB: today_invoice_count is 0');
assertDash($empty7d['summary']['customer_receivables'] === '0.00', 'Empty DB: customer_receivables is 0.00');
assertDash($empty7d['summary']['supplier_payables'] === '0.00', 'Empty DB: supplier_payables is 0.00');
assertDash(count($empty7d['sales_trend']) === 7, 'Empty DB: 7d range returns 7 zero-filled points');
assertDash(count($service->getDashboardData('30d')['sales_trend']) === 30, 'Empty DB: 30d range returns 30 points');
assertDash(count($service->getDashboardData('year')['sales_trend']) === 12, 'Empty DB: year range returns 12 months');
assertDash($empty7d['low_stock_products'] === [], 'Empty DB: low_stock_products is empty');
assertDash($empty7d['recent_sales'] === [], 'Empty DB: recent_sales is empty');
assertDash($empty7d['recent_purchases'] === [], 'Empty DB: recent_purchases is empty');

// 2. Invalid range parameter rejected by DashboardController
$controller = new DashboardController($service);
$got422 = false;
try {
    $controller->index(new Request('GET', '/api/v1/dashboard', ['range' => 'invalid_range']));
} catch (ValidationException $e) {
    $got422 = $e->getStatusCode() === 422 && isset($e->getErrors()['range']);
}
assertDash($got422, 'Controller rejects invalid range with 422 ValidationException');

// 3. Controlled fixture verification inside a rolled-back transaction (zero data persisted)
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$monthStart = (new DateTimeImmutable('first day of this month'))->format('Y-m-d');

try {
    Database::transaction(static function (PDO $pdo) use ($service, $today, $monthStart): void {
        $catId = (int) $pdo->query('SELECT id FROM categories LIMIT 1')->fetchColumn();
        $unitId = (int) $pdo->query('SELECT id FROM units LIMIT 1')->fetchColumn();

        $pdo->prepare('INSERT INTO customers (name, state_code) VALUES (?, ?)')->execute(['Fixture Customer', '27']);
        $customerId = (int) $pdo->lastInsertId();

        $pdo->prepare('INSERT INTO suppliers (name, state_code) VALUES (?, ?)')->execute(['Fixture Supplier', '27']);
        $supplierId = (int) $pdo->lastInsertId();

        // Low-stock & out-of-stock products
        $prodStmt = $pdo->prepare(
            'INSERT INTO products (category_id, unit_id, sku, name, cost_price, selling_price, min_stock_level, current_stock, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
        );
        // Alerts are computed from active size/colour variants.
        $variantStmt = $pdo->prepare(
            'INSERT INTO product_variants (product_id, size, colour, min_stock_level, current_stock) VALUES (?, ?, ?, ?, ?)'
        );
        $prodStmt->execute([$catId, $unitId, 'FIX-LOW-01', 'Fixture Low Item', 50.00, 80.00, 10.000, 4.000]);
        $variantStmt->execute([$pdo->lastInsertId(), '36', 'Blue', 10, 4]);
        $prodStmt->execute([$catId, $unitId, 'FIX-OUT-01', 'Fixture Out Item', 20.00, 35.00, 5.000, 0.000]);
        $variantStmt->execute([$pdo->lastInsertId(), '38', 'Black', 5, 0]);

        // Finalized invoice today: 1000.00, paid 300.00 => 700.00 receivable
        $invStmt = $pdo->prepare(
            'INSERT INTO invoices (customer_id, invoice_number, invoice_date, customer_name_snapshot, subtotal, taxable_amount, total_amount, paid_amount, balance_amount, payment_status, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $invStmt->execute([$customerId, 'FIX-INV-001', $today, 'Fixture Customer', 1000.00, 1000.00, 1000.00, 300.00, 700.00, 'partial', 'finalized']);
        $inv1Id = (int) $pdo->lastInsertId();

        // Draft and cancelled invoices today (must be excluded)
        $invStmt->execute([$customerId, 'FIX-INV-DRAFT', $today, 'Fixture Customer', 999.00, 999.00, 999.00, 0.00, 999.00, 'unpaid', 'draft']);
        $invStmt->execute([$customerId, 'FIX-INV-CANC', $today, 'Fixture Customer', 888.00, 888.00, 888.00, 0.00, 888.00, 'unpaid', 'cancelled']);

        // Finalized invoice on 1st of month: 500.00 unpaid => +500.00 receivable (total 1200.00)
        $invStmt->execute([$customerId, 'FIX-INV-002', $monthStart, 'Fixture Customer', 500.00, 500.00, 500.00, 0.00, 500.00, 'unpaid', 'finalized']);

        // Completed payment 300.00 + reversed payment 100.00 (reversed must be ignored)
        $payStmt = $pdo->prepare(
            'INSERT INTO payments (invoice_id, customer_id, payment_number, payment_date, amount, payment_method, status) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $payStmt->execute([$inv1Id, $customerId, 'FIX-PAY-001', $today, 300.00, 'cash', 'completed']);
        $payStmt->execute([$inv1Id, $customerId, 'FIX-PAY-REV', $today, 100.00, 'cash', 'reversed']);

        // Received purchase this month: 800.00, paid 200.00 => 600.00 payable
        $purStmt = $pdo->prepare(
            'INSERT INTO purchases (supplier_id, purchase_number, purchase_date, subtotal, taxable_amount, total_amount, paid_amount, balance_amount, payment_status, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $purStmt->execute([$supplierId, 'FIX-PUR-001', $today, 800.00, 800.00, 800.00, 200.00, 600.00, 'partial', 'received']);
        $pur1Id = (int) $pdo->lastInsertId();

        // Cancelled purchase (must be excluded)
        $purStmt->execute([$supplierId, 'FIX-PUR-CANC', $today, 400.00, 400.00, 400.00, 0.00, 400.00, 'unpaid', 'cancelled']);

        $spStmt = $pdo->prepare(
            'INSERT INTO supplier_payments (supplier_id, purchase_id, payment_number, payment_date, amount, payment_method, status) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $spStmt->execute([$supplierId, $pur1Id, 'FIX-SPAY-001', $today, 200.00, 'upi', 'completed']);

        $result = $service->getDashboardData('7d');

        assertDash($result['summary']['today_sales'] === '1000.00', 'Fixtures: today_sales excludes draft & cancelled');
        assertDash($result['summary']['today_invoice_count'] === 1, 'Fixtures: today_invoice_count is 1');
        assertDash($result['summary']['month_sales'] === '1500.00', 'Fixtures: month_sales sums finalized invoices');
        assertDash($result['summary']['month_purchases'] === '800.00', 'Fixtures: month_purchases excludes cancelled');
        assertDash($result['summary']['customer_receivables'] === '1200.00', 'Fixtures: customer_receivables subtracts only completed payments');
        assertDash($result['summary']['supplier_payables'] === '600.00', 'Fixtures: supplier_payables subtracts completed supplier payments');
        assertDash(count($result['low_stock_products']) === 2, 'Fixtures: detects low_stock and out_of_stock products');
        assertDash($result['low_stock_products'][0]['stock_status'] === 'out_of_stock', 'Fixtures: out_of_stock prioritized');
        assertDash(count($result['recent_sales']) === 2 && $result['recent_sales'][0]['invoice_number'] === 'FIX-INV-001', 'Fixtures: recent_sales returns finalized invoices');
        assertDash(count($result['recent_purchases']) === 1 && $result['recent_purchases'][0]['purchase_number'] === 'FIX-PUR-001', 'Fixtures: recent_purchases returns received purchases');

        throw new TestRollbackSentinel();
    });
} catch (TestRollbackSentinel $ignored) {
    // Expected rollback
}

$afterVerify = $service->getDashboardData('7d');
assertDash($afterVerify['summary']['today_sales'] === '0.00', 'Fixtures rolled back cleanly; DB remains clean');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
