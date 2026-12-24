<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\ValidationException;
use App\Models\CategoryRepository;
use App\Models\CustomerRepository;
use App\Models\ExpenseRepository;
use App\Models\SupplierRepository;
use App\Models\UnitRepository;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReportService;
use App\Services\ReturnService;

Env::load(dirname(__DIR__));

final class ReportTestRollback extends RuntimeException
{
}

$passed = 0;
$failed = 0;

function assertRep(bool $cond, string $label): void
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

$reportService = new ReportService();

// 1. Invalid date range rejected with 422
$badRange = false;
try {
    $reportService->salesReport(['date_from' => '2026-12-20', 'date_to' => '2026-12-01']);
} catch (ValidationException $e) {
    $badRange = $e->getStatusCode() === 422;
}
assertRep($badRange, 'Invalid date range (from > to) rejected with 422');

// 2. Empty date range returns zeroed summaries
$emptySales = $reportService->salesReport(['date_from' => '2020-01-01', 'date_to' => '2020-01-31']);
assertRep($emptySales['summary']['net_sales'] === '0.00' && $emptySales['summary']['invoice_count'] === 0, 'Empty date range returns 0.00 sales');

// 3. Full transactional integration tests across all 8 reports
$catRepo = new CategoryRepository();
$unitRepo = new UnitRepository();
$custRepo = new CustomerRepository();
$suppRepo = new SupplierRepository();
$prodService = new ProductService();
$purService = new PurchaseService();
$invService = new InvoiceService();
$payService = new PaymentService();
$retService = new ReturnService();
$expRepo = new ExpenseRepository();

try {
    Database::transaction(static function (PDO $pdo) use (
        $catRepo,
        $unitRepo,
        $custRepo,
        $suppRepo,
        $prodService,
        $purService,
        $invService,
        $payService,
        $retService,
        $expRepo,
        $reportService
    ): void {
        $catId = (int) $catRepo->listAll()[0]['id'];
        $unitId = (int) $unitRepo->listAll()[0]['id'];
        $expCatId = (int) $expRepo->listCategories()[0]['id'];
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');

        $custId = $custRepo->create(['name' => 'Report Buyer', 'phone' => null, 'email' => null, 'gstin' => null, 'state_name' => 'MH', 'state_code' => '27', 'billing_address' => null, 'shipping_address' => null, 'is_active' => true, 'notes' => null]);
        $suppId = $suppRepo->create(['name' => 'Report Vendor', 'contact_person' => null, 'phone' => null, 'email' => null, 'gstin' => null, 'state_name' => 'MH', 'state_code' => '27', 'address' => null, 'is_active' => true, 'notes' => null]);

        $prod = $prodService->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => 'REP-TEST-01',
            'name' => 'Report Widget',
            'cost_price' => '100.00',
            'selling_price' => '200.00',
            'gst_rate' => '18.00',
            'tax_type' => 'taxable',
            'opening_stock' => 10,
        ]);
        $prodId = (int) $prod['id'];

        // Purchase 5 @ 100 + 18% GST = 590.00 (draft ignored)
        $pur = $purService->create([
            'supplier_id' => $suppId,
            'purchase_date' => $today,
            'status' => 'received',
            'items' => [['product_id' => $prodId, 'quantity' => 5, 'unit_cost' => '100.00']],
        ]);
        $purService->create([
            'supplier_id' => $suppId,
            'purchase_date' => $today,
            'status' => 'draft',
            'items' => [['product_id' => $prodId, 'quantity' => 9, 'unit_cost' => '100.00']],
        ]);

        // Invoice 4 @ 200 = 800.00 (draft ignored)
        $inv = $invService->create([
            'customer_id' => $custId,
            'invoice_date' => $today,
            'status' => 'finalized',
            'items' => [['product_id' => $prodId, 'quantity' => 4, 'unit_price' => '200.00']],
        ]);
        $invService->create([
            'customer_id' => $custId,
            'invoice_date' => $today,
            'status' => 'draft',
            'items' => [['product_id' => $prodId, 'quantity' => 2, 'unit_price' => '200.00']],
        ]);

        // Payment 300.00 + reversed 100.00
        $payService->recordCustomerPayment(['invoice_id' => (int) $inv['id'], 'payment_date' => $today, 'amount' => '300.00', 'payment_method' => 'cash']);
        $revPay = $payService->recordCustomerPayment(['invoice_id' => (int) $inv['id'], 'payment_date' => $today, 'amount' => '100.00', 'payment_method' => 'upi']);
        $payService->reverseCustomerPayment((int) $revPay['id']);

        // Sales return 1 unit (200.00) + Purchase return 1 unit (118.00)
        $retService->createSalesReturn([
            'invoice_id' => (int) $inv['id'],
            'return_date' => $today,
            'items' => [['invoice_item_id' => (int) $inv['items'][0]['id'], 'quantity' => 1, 'restock' => true]],
        ]);
        $retService->createPurchaseReturn([
            'purchase_id' => (int) $pur['id'],
            'return_date' => $today,
            'items' => [['purchase_item_id' => (int) $pur['items'][0]['id'], 'quantity' => 1]],
        ]);

        // Expense 150.00 + 27.00 GST = 177.00
        $expRepo->create([
            'expense_category_id' => $expCatId,
            'expense_number' => 'EXP-REP-01',
            'expense_date' => $today,
            'title' => 'Courier',
            'vendor_name' => 'Local',
            'amount' => '150.00',
            'gst_amount' => '27.00',
            'total_amount' => '177.00',
            'payment_method' => 'cash',
            'reference_number' => null,
            'notes' => null,
        ]);

        // Verify Sales Report (day, week, month)
        $srDay = $reportService->salesReport(['date_from' => $today, 'date_to' => $today, 'group_by' => 'day', 'search' => 'Report']);
        assertRep($srDay['summary']['gross_sales'] === '800.00' && $srDay['summary']['sales_returns'] === '200.00' && $srDay['summary']['net_sales'] === '600.00', 'Sales report deducts returns and excludes drafts');
        assertRep(count($reportService->salesReport(['date_from' => $today, 'date_to' => $today, 'group_by' => 'week'])['trend']) === 1, 'Sales report supports week grouping');
        assertRep(count($reportService->salesReport(['date_from' => $today, 'date_to' => $today, 'group_by' => 'month'])['trend']) === 1, 'Sales report supports month grouping');

        // Verify Purchase Report
        $pr = $reportService->purchasesReport(['date_from' => $today, 'date_to' => $today, 'group_by' => 'day']);
        assertRep($pr['summary']['gross_purchases'] === '590.00' && $pr['summary']['purchase_returns'] === '118.00' && $pr['summary']['net_purchases'] === '472.00', 'Purchase report deducts returns and excludes drafts');

        // Verify Inventory Report (stock = 10 + 5 - 4 + 1 - 1 = 11.000 => 1100.00)
        $ir = $reportService->inventoryReport(['search' => 'REP-TEST-01']);
        assertRep($ir['summary']['total_cost_valuation'] === '1100.00' && $ir['valuation_basis'] === 'current_product_cost_price', 'Inventory report values stock and documents cost basis');

        // Verify P&L Report: Net Revenue = 800 - 200 = 600, Est COGS = 300, Est Gross = 300, Expenses = 150, Est Net = 150
        $pl = $reportService->profitLossReport(['date_from' => $today, 'date_to' => $today]);
        assertRep(
            $pl['actual']['net_sales_revenue'] === '600.00'
            && $pl['actual']['operating_expenses'] === '150.00'
            && $pl['estimated']['is_estimated'] === true
            && $pl['estimated']['estimated_net_profit'] === '150.00',
            'Profit & Loss separates actual revenue/expenses from estimated COGS/profit'
        );

        // Sales carry no GST. Purchase GST net of returns remains 90 - 18 = 72.
        $gst = $reportService->gstReport(['date_from' => $today, 'date_to' => $today]);
        assertRep($gst['output_gst']['net_total_gst'] === '0.00' && $gst['input_gst']['net_total_gst'] === '72.00' && $gst['net_gst_payable_estimate'] === '-72.00', 'GST report reconciles output, input, and returns');
        assertRep(
            $gst['output_gst']['gross_sales']['taxable_amount'] === '0.00'
            && $gst['output_gst']['sales_returns']['taxable_amount'] === '0.00'
            && $gst['sales_by_tax_type'][0]['tax_type'] === 'non_gst'
            && $gst['sales_by_tax_type'][0]['taxable_amount'] === '0.00',
            'Untaxed sales and refunds do not increase reported taxable turnover'
        );

        // Verify Outstanding Reports (Cust = 800 - 300 - 200 = 300.00; Supp = 590 - 118 = 472.00)
        $co = $reportService->customerOutstandingReport(['search' => 'Report Buyer']);
        $so = $reportService->supplierOutstandingReport(['search' => 'Report Vendor']);
        assertRep($co['summary']['total_receivables'] === '300.00' && $so['summary']['total_payables'] === '472.00', 'Outstanding reports exclude reversed payments and deduct returns');

        // Verify Expense Report
        $er = $reportService->expensesReport(['date_from' => $today, 'date_to' => $today, 'group_by' => 'month']);
        assertRep($er['summary']['total_amount'] === '177.00' && count($er['by_category']) === 1, 'Expense report aggregates totals and categories');

        throw new ReportTestRollback();
    });
} catch (ReportTestRollback $ignored) {
    // Expected rollback
}

$leftover = (int) Database::connect()->query("SELECT COUNT(*) FROM products WHERE sku = 'REP-TEST-01'")->fetchColumn();
assertRep($leftover === 0, 'Report test fixtures rolled back cleanly');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
