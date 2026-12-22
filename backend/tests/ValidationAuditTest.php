<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\ExpenseController;
use App\Controllers\InventoryController;
use App\Controllers\InvoiceController;
use App\Controllers\PaymentController;
use App\Controllers\PurchaseController;
use App\Controllers\ReportController;
use App\Controllers\ReturnController;
use App\Exceptions\ConflictException;
use App\Exceptions\UnauthorizedException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Middleware\AuthMiddleware;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReturnService;
use App\Validators\Validator;

Env::load(dirname(__DIR__));

$passed = 0;
$failed = 0;

function assertVal(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

function expectsValidation(callable $fn): bool
{
    try {
        $fn();
        return false;
    } catch (ValidationException) {
        return true;
    }
}

$pdo = Database::connect();
$productService = new ProductService();
$purchaseService = new PurchaseService();
$invoiceService = new InvoiceService();
$paymentService = new PaymentService();
$returnService = new ReturnService();

$today = date('Y-m-d');
$futureDate = date('Y-m-d', strtotime('+5 days'));
$yesterday = date('Y-m-d', strtotime('-1 day'));
$twoDaysAgo = date('Y-m-d', strtotime('-2 days'));

// 1. Whitespace-only & control chars & Unicode preservation
assertVal(expectsValidation(fn () => Validator::validate(['name' => '   '], ['name' => 'required|string|max:100'])), 'Whitespace-only required string rejected');
assertVal(expectsValidation(fn () => Validator::validate(['name' => "Bad\x07Name"], ['name' => 'required|string|max:100'])), 'Control characters rejected in strings');
$uni = Validator::validate(['name' => '  श्रीया पाटील  '], ['name' => 'required|string|max:100']);
assertVal($uni['name'] === 'श्रीया पाटील', 'Unicode Indian name preserved and trimmed');

// 2. Date validations: impossible dates, leap years, malformed dates, future dates
assertVal(expectsValidation(fn () => Validator::validate(['d' => '2026-02-31'], ['d' => 'required|date'])), 'Impossible date 2026-02-31 rejected');
assertVal(expectsValidation(fn () => Validator::validate(['d' => '2025-02-29'], ['d' => 'required|date'])), 'Non-leap year 2025-02-29 rejected');
$leap = Validator::validate(['d' => '2024-02-29'], ['d' => 'required|date|not_future']);
assertVal($leap['d'] === '2024-02-29', 'Valid leap year 2024-02-29 accepted');
assertVal(expectsValidation(fn () => Validator::validate(['d' => '21-12-2026'], ['d' => 'required|date'])), 'Malformed date format rejected');
assertVal(expectsValidation(fn () => Validator::validate(['d' => $futureDate], ['d' => 'required|date|not_future'])), 'Future transaction date rejected');

// 3. Report invalid date range (from > to)
$repCtrl = new ReportController();
assertVal(expectsValidation(fn () => $repCtrl->sales(new Request('GET', '/api/v1/reports/sales', ['date_from' => $today, 'date_to' => $yesterday]))), 'Report date_from > date_to rejected with 422');

// 4. Quantities, monetary, percentages
assertVal(expectsValidation(fn () => Validator::validate(['q' => '1.5'], ['q' => 'required|integer|positive|max_value:1000000'])), 'Decimal clothing quantity 1.5 rejected');
assertVal(expectsValidation(fn () => Validator::validate(['q' => -1], ['q' => 'required|integer|positive|max_value:1000000'])), 'Negative quantity -1 rejected');
assertVal(expectsValidation(fn () => Validator::validate(['q' => 1000001], ['q' => 'required|integer|positive|max_value:1000000'])), 'Oversized quantity > 1,000,000 rejected');
assertVal(expectsValidation(fn () => Validator::validate(['p' => '-10.00'], ['p' => 'required|decimal:2|min_value:0'])), 'Negative monetary value rejected');
assertVal(expectsValidation(fn () => Validator::validate(['p' => '10.999'], ['p' => 'required|decimal:2|min_value:0'])), 'Monetary > 2 decimal places rejected');
assertVal(expectsValidation(fn () => Validator::validate(['pct' => '105.00'], ['pct' => 'required|decimal:2|min_value:0|max_value:100'])), 'Percentage > 100% rejected');

// 5. GSTIN, email, phone
assertVal(expectsValidation(fn () => Validator::validate(['g' => 'INVALIDGSTIN123'], ['g' => 'required|gstin'])), 'Invalid GSTIN rejected');
assertVal(expectsValidation(fn () => Validator::validate(['e' => 'not-an-email'], ['e' => 'required|email'])), 'Invalid email rejected');
$validPhone = Validator::validate(['p' => '+91 98200-12345'], ['p' => 'required|phone']);
assertVal($validPhone['p'] === '+91 98200-12345', 'Valid formatted Indian mobile number accepted');

// 6. Unauthorized request blocked
$unauth = false;
try {
    AuthMiddleware::requireAuth(new Request('GET', '/api/v1/products'));
} catch (UnauthorizedException) {
    $unauth = true;
}
assertVal($unauth, 'Unauthenticated business endpoint blocked with 401');

// 7. DB-backed chronology, variant, purchase, invoice, payment & return validations inside rolled-back transaction
$catId = (int) $pdo->query("SELECT id FROM categories WHERE is_active = 1 LIMIT 1")->fetchColumn();
$unitId = (int) $pdo->query("SELECT id FROM units WHERE short_name = 'pcs' LIMIT 1")->fetchColumn();

$createdProdIds = [];
$createdCustIds = [];
$createdSupIds = [];
$createdPurIds = [];
$createdInvIds = [];

try {
    $suffix = bin2hex(random_bytes(3));
    // Invalid size & colour rejected
    assertVal(expectsValidation(fn () => $productService->create([
        'category_id' => $catId, 'unit_id' => $unitId, 'sku' => 'BADSZ-' . $suffix, 'name' => 'Bad Size Kurti',
        'cost_price' => '100.00', 'selling_price' => '200.00',
        'variants' => [['size' => '33', 'colour' => 'Black', 'opening_stock' => 2]],
    ])), 'Invalid clothing size (33) rejected');

    assertVal(expectsValidation(fn () => $productService->create([
        'category_id' => $catId, 'unit_id' => $unitId, 'sku' => 'BADCL-' . $suffix, 'name' => 'Bad Colour Kurti',
        'cost_price' => '100.00', 'selling_price' => '200.00',
        'variants' => [['size' => '36', 'colour' => 'Neon', 'opening_stock' => 2]],
    ])), 'Invalid clothing colour (Neon) rejected');

    $prod = $productService->create([
        'category_id' => $catId, 'unit_id' => $unitId, 'sku' => 'VAL-' . $suffix, 'name' => "Val Kurti {$suffix}",
        'cost_price' => '200.00', 'selling_price' => '400.00', 'gst_rate' => '5.00',
        'variants' => [['size' => '36', 'colour' => 'Black', 'opening_stock' => 5]],
    ]);
    $createdProdIds[] = (int) $prod['id'];
    $varId = (int) $prod['variants'][0]['id'];

    $pdo->prepare("INSERT INTO customers (name, phone, state_code, is_active) VALUES (?, ?, '27', 1)")
        ->execute(["Val Cust {$suffix}", '98111' . random_int(10000, 99999)]);
    $custId = (int) $pdo->lastInsertId();
    $createdCustIds[] = $custId;

    $pdo->prepare("INSERT INTO suppliers (name, phone, state_code, is_active) VALUES (?, ?, '27', 1)")
        ->execute(["Val Sup {$suffix}", '98222' . random_int(10000, 99999)]);
    $supId = (int) $pdo->lastInsertId();
    $createdSupIds[] = $supId;

    // Purchase chronology: due_date < purchase_date rejected
    assertVal(expectsValidation(fn () => $purchaseService->create([
        'supplier_id' => $supId, 'purchase_date' => $today, 'due_date' => $yesterday, 'status' => 'draft',
        'items' => [['product_id' => (int) $prod['id'], 'variant_id' => $varId, 'quantity' => 2, 'unit_cost' => '200.00']],
    ])), 'Purchase due_date < purchase_date rejected');

    $pur = $purchaseService->create([
        'supplier_id' => $supId, 'purchase_date' => $yesterday, 'status' => 'received',
        'items' => [['product_id' => (int) $prod['id'], 'variant_id' => $varId, 'quantity' => 3, 'unit_cost' => '200.00']],
    ]);
    $createdPurIds[] = (int) $pur['id'];

    // Duplicate receive blocked
    $dupPurBlocked = false;
    try {
        $purchaseService->receiveDraft((int) $pur['id']);
    } catch (ConflictException) {
        $dupPurBlocked = true;
    }
    assertVal($dupPurBlocked, 'Receiving already-received purchase blocked with 409');

    // Supplier payment date < purchase_date rejected
    assertVal(expectsValidation(fn () => $paymentService->recordSupplierPayment([
        'purchase_id' => (int) $pur['id'], 'payment_date' => $twoDaysAgo, 'amount' => '100.00', 'payment_method' => 'cash',
    ])), 'Supplier payment date before purchase_date rejected');

    // Purchase return date < purchase_date rejected
    assertVal(expectsValidation(fn () => $returnService->createPurchaseReturn([
        'purchase_id' => (int) $pur['id'], 'return_date' => $twoDaysAgo,
        'items' => [['purchase_item_id' => (int) $pur['items'][0]['id'], 'quantity' => 1]],
    ])), 'Purchase return date before purchase_date rejected');

    // Invoice due_date < invoice_date & discount > 100% rejected
    assertVal(expectsValidation(fn () => $invoiceService->create([
        'customer_id' => $custId, 'invoice_date' => $today, 'due_date' => $yesterday, 'status' => 'draft',
        'items' => [['product_id' => (int) $prod['id'], 'variant_id' => $varId, 'quantity' => 1, 'unit_price' => '400.00']],
    ])), 'Invoice due_date < invoice_date rejected');

    assertVal(expectsValidation(fn () => $invoiceService->create([
        'customer_id' => $custId, 'invoice_date' => $today, 'discount_type' => 'percent', 'discount_value' => '120.00', 'status' => 'draft',
        'items' => [['product_id' => (int) $prod['id'], 'variant_id' => $varId, 'quantity' => 1, 'unit_price' => '400.00']],
    ])), 'Invoice percent discount > 100% rejected');

    $inv = $invoiceService->create([
        'customer_id' => $custId, 'invoice_date' => $yesterday, 'status' => 'finalized',
        'items' => [['product_id' => (int) $prod['id'], 'variant_id' => $varId, 'quantity' => 2, 'unit_price' => '400.00']],
    ]);
    $createdInvIds[] = (int) $inv['id'];

    // Customer payment date < invoice_date rejected
    assertVal(expectsValidation(fn () => $paymentService->recordCustomerPayment([
        'invoice_id' => (int) $inv['id'], 'payment_date' => $twoDaysAgo, 'amount' => '100.00', 'payment_method' => 'cash',
    ])), 'Customer payment date before invoice_date rejected');

    // Customer overpayment rejected
    assertVal(expectsValidation(fn () => $paymentService->recordCustomerPayment([
        'invoice_id' => (int) $inv['id'], 'payment_date' => $today, 'amount' => '99999.00', 'payment_method' => 'cash',
    ])), 'Customer overpayment rejected');

    // Sales return date < invoice_date rejected
    assertVal(expectsValidation(fn () => $returnService->createSalesReturn([
        'invoice_id' => (int) $inv['id'], 'return_date' => $twoDaysAgo,
        'items' => [['invoice_item_id' => (int) $inv['items'][0]['id'], 'quantity' => 1, 'restock' => true]],
    ])), 'Sales return date before invoice_date rejected');

    // Excessive sales return rejected
    assertVal(expectsValidation(fn () => $returnService->createSalesReturn([
        'invoice_id' => (int) $inv['id'], 'return_date' => $today,
        'items' => [['invoice_item_id' => (int) $inv['items'][0]['id'], 'quantity' => 10, 'restock' => true]],
    ])), 'Excessive sales return quantity rejected');
} finally {
    foreach ($createdInvIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE reference_type = 'invoice' AND reference_id = {$id}");
        $pdo->exec("DELETE FROM invoices WHERE id = {$id}");
    }
    foreach ($createdPurIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE reference_type = 'purchase' AND reference_id = {$id}");
        $pdo->exec("DELETE FROM purchases WHERE id = {$id}");
    }
    foreach ($createdProdIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE product_id = {$id}");
        $pdo->exec("DELETE FROM product_variants WHERE product_id = {$id}");
        $pdo->exec("DELETE FROM products WHERE id = {$id}");
    }
    foreach ($createdCustIds as $id) {
        $pdo->exec("DELETE FROM customers WHERE id = {$id}");
    }
    foreach ($createdSupIds as $id) {
        $pdo->exec("DELETE FROM suppliers WHERE id = {$id}");
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
