<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\ExpenseController;
use App\Exceptions\ConflictException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Models\CategoryRepository;
use App\Models\CustomerRepository;
use App\Models\ExpenseRepository;
use App\Models\ProductRepository;
use App\Models\SupplierRepository;
use App\Models\UnitRepository;
use App\Services\DashboardService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReturnService;

Env::load(dirname(__DIR__));

final class FinTestRollback extends RuntimeException
{
}

$passed = 0;
$failed = 0;

function assertFin(bool $cond, string $label): void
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

$catRepo = new CategoryRepository();
$unitRepo = new UnitRepository();
$custRepo = new CustomerRepository();
$suppRepo = new SupplierRepository();
$prodRepo = new ProductRepository();
$prodService = new ProductService();
$invService = new InvoiceService();
$purService = new PurchaseService();
$payService = new PaymentService();
$retService = new ReturnService();
$expCtrl = new ExpenseController(new ExpenseRepository());
$dashService = new DashboardService();

// Invalid invoice/purchase references
$badInvPay = false;
try {
    $payService->recordCustomerPayment(['invoice_id' => 9999999, 'payment_date' => '2026-12-18', 'amount' => '10.00', 'payment_method' => 'cash']);
} catch (ValidationException $e) {
    $badInvPay = true;
}
assertFin($badInvPay, 'Invalid invoice reference rejected on customer payment');

$badPurPay = false;
try {
    $payService->recordSupplierPayment(['purchase_id' => 9999999, 'payment_date' => '2026-12-18', 'amount' => '10.00', 'payment_method' => 'cash']);
} catch (ValidationException $e) {
    $badPurPay = true;
}
assertFin($badPurPay, 'Invalid purchase reference rejected on supplier payment');

try {
    Database::transaction(static function (PDO $pdo) use (
        $catRepo,
        $unitRepo,
        $custRepo,
        $suppRepo,
        $prodRepo,
        $prodService,
        $invService,
        $purService,
        $payService,
        $retService,
        $expCtrl,
        $dashService
    ): void {
        $catId = (int) $catRepo->listAll()[0]['id'];
        $unitId = (int) $unitRepo->listAll()[0]['id'];
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $baseDash = $dashService->getDashboardData('7d');
        $baseReceivableCents = (int) round(((float) ($baseDash['summary']['customer_receivables'] ?? 0)) * 100);
        $basePayableCents = (int) round(((float) ($baseDash['summary']['supplier_payables'] ?? 0)) * 100);

        $custId = $custRepo->create(['name' => 'Fin Customer', 'phone' => null, 'email' => null, 'gstin' => null, 'state_name' => 'MH', 'state_code' => '27', 'billing_address' => null, 'shipping_address' => null, 'is_active' => true, 'notes' => null]);
        $suppId = $suppRepo->create(['name' => 'Fin Supplier', 'contact_person' => null, 'phone' => null, 'email' => null, 'gstin' => null, 'state_name' => 'MH', 'state_code' => '27', 'address' => null, 'is_active' => true, 'notes' => null]);

        $prod = $prodService->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => 'FIN-TEST-01',
            'name' => 'Fin Test Item',
            'cost_price' => '100.00',
            'selling_price' => '200.00',
            'gst_rate' => '18.00',
            'tax_type' => 'taxable',
            'opening_stock' => 10,
        ]);
        $prodId = (int) $prod['id'];

        // Purchase 5 units @ 100 + 18% GST = 590.00 => stock becomes 15.000
        $pur = $purService->create([
            'supplier_id' => $suppId,
            'purchase_date' => $today,
            'status' => 'received',
            'items' => [['product_id' => $prodId, 'quantity' => 5, 'unit_cost' => '100.00']],
        ]);
        $purId = (int) $pur['id'];
        $purItemId = (int) $pur['items'][0]['id'];

        // Invoice 4 units @ 200 = 800.00 => stock becomes 11.000
        $inv = $invService->create([
            'customer_id' => $custId,
            'invoice_date' => $today,
            'status' => 'finalized',
            'items' => [['product_id' => $prodId, 'quantity' => 4, 'unit_price' => '200.00']],
        ]);
        $invId = (int) $inv['id'];
        $invItemId = (int) $inv['items'][0]['id'];

        // Partial & multiple customer payments (300 + 200 = 500, balance = 300)
        $p1 = $payService->recordCustomerPayment(['invoice_id' => $invId, 'payment_date' => $today, 'amount' => '300.00', 'payment_method' => 'cash']);
        $p2 = $payService->recordCustomerPayment(['invoice_id' => $invId, 'payment_date' => $today, 'amount' => '200.00', 'payment_method' => 'upi']);
        $invAfterPay = $invService->getDetail($invId);
        assertFin($invAfterPay['paid_amount'] === '500.00' && $invAfterPay['balance_amount'] === '300.00' && $invAfterPay['payment_status'] === 'partial', 'Partial & multiple customer payments update invoice balance');

        // Overpayment prevented
        $overPay = false;
        try {
            $payService->recordCustomerPayment(['invoice_id' => $invId, 'payment_date' => $today, 'amount' => '500.00', 'payment_method' => 'cash']);
        } catch (ValidationException $e) {
            $overPay = true;
        }
        assertFin($overPay, 'Customer overpayment prevented with 422');

        // Reverse payment p2 -> paid becomes 300, balance 500; duplicate reverse 409
        $payService->reverseCustomerPayment((int) $p2['id']);
        assertFin($invService->getDetail($invId)['balance_amount'] === '500.00', 'Customer payment reversal restores invoice balance');
        $dupRev = false;
        try {
            $payService->reverseCustomerPayment((int) $p2['id']);
        } catch (ConflictException $e) {
            $dupRev = $e->getStatusCode() === 409;
        }
        assertFin($dupRev, 'Duplicate customer payment reversal blocked with 409');

        // Supplier partial payment & reversal
        $sp1 = $payService->recordSupplierPayment(['purchase_id' => $purId, 'payment_date' => $today, 'amount' => '200.00', 'payment_method' => 'bank_transfer']);
        assertFin($purService->getDetail($purId)['balance_amount'] === '390.00', 'Supplier partial payment updates purchase balance');
        $payService->reverseSupplierPayment((int) $sp1['id']);
        assertFin($purService->getDetail($purId)['balance_amount'] === '590.00', 'Supplier payment reversal restores purchase balance');

        // Sales return: 1 unit restocked (stock 11 -> 12) + 1 unit damaged/non-restockable (stock stays 12)
        $sr1 = $retService->createSalesReturn([
            'invoice_id' => $invId,
            'return_date' => $today,
            'items' => [['invoice_item_id' => $invItemId, 'quantity' => 1, 'restock' => true]],
        ]);
        assertFin($sr1['total_amount'] === '200.00' && (string) $prodRepo->findById($prodId)['current_stock'] === '12', 'Sales return credits the selling price (200.00) and restocks inventory');

        $sr2 = $retService->createSalesReturn([
            'invoice_id' => $invId,
            'return_date' => $today,
            'items' => [['invoice_item_id' => $invItemId, 'quantity' => 1, 'restock' => false]],
        ]);
        assertFin($sr2['total_amount'] === '200.00' && (string) $prodRepo->findById($prodId)['current_stock'] === '12', 'Damaged/non-restockable sales return does not increase sellable stock');

        // Over-return prevention (only 2 of 4 left)
        $overSr = false;
        try {
            $retService->createSalesReturn([
                'invoice_id' => $invId,
                'return_date' => $today,
                'items' => [['invoice_item_id' => $invItemId, 'quantity' => 3]],
            ]);
        } catch (ValidationException $e) {
            $overSr = true;
        }
        assertFin($overSr, 'Sales over-return prevented with 422');

        // Purchase return: 2 units @ 100 + 18% GST = 236.00 => stock 12 -> 10
        $pr1 = $retService->createPurchaseReturn([
            'purchase_id' => $purId,
            'return_date' => $today,
            'items' => [['purchase_item_id' => $purItemId, 'quantity' => 2]],
        ]);
        assertFin($pr1['total_amount'] === '236.00' && (string) $prodRepo->findById($prodId)['current_stock'] === '10', 'Purchase return calculates GST (236.00) and deducts stock');

        // Purchase over-return prevented
        $overPr = false;
        try {
            $retService->createPurchaseReturn([
                'purchase_id' => $purId,
                'return_date' => $today,
                'items' => [['purchase_item_id' => $purItemId, 'quantity' => 4]],
            ]);
        } catch (ValidationException $e) {
            $overPr = true;
        }
        assertFin($overPr, 'Purchase over-return prevented with 422');

        $saleLine = $retService->sources(['kind' => 'sales', 'document_id' => $invId])[0];
        $purchaseLine = $retService->sources(['kind' => 'purchase', 'document_id' => $purId])[0];
        assertFin((int) $saleLine['quantity'] === 4 && (int) $saleLine['returned_quantity'] === 2
            && $saleLine['credit_paise'] === 80000, 'Sales lookup separates sold and previously returned quantity');
        assertFin((int) $purchaseLine['quantity'] === 5 && (int) $purchaseLine['returned_quantity'] === 2
            && $purchaseLine['credit_paise'] === 59000, 'Purchase lookup includes prior returns and tax');
        foreach (['sales' => $saleLine, 'purchase' => $purchaseLine] as $kind => $line) {
            $matches = $retService->sources(['kind' => $kind, 'barcode' => $line['barcode']]);
            assertFin(count($matches) === 1 && $matches[0]['item_id'] === $line['item_id']
                && $matches[0]['unit_price'] === $line['unit_price'], 'Barcode resolves the original ' . $kind . ' line');
        }
        $blocked = false;
        try {
            $retService->createSalesReturn([
                'invoice_id' => $invId, 'return_date' => $today,
                'items' => array_fill(0, 2, ['invoice_item_id' => $invItemId, 'quantity' => 2]),
            ]);
        } catch (ValidationException $e) {
            $blocked = true;
        }
        assertFin($blocked && (int) $prodRepo->findById($prodId)['current_stock'] === 10, 'Duplicate return lines cannot bypass the limit');

        // Dashboard balance compatibility:
        // Invoice 800 - paid 300 - returns 400 = +100.00 receivable
        // Purchase 590 - paid 0 - returns 236 = +354.00 payable
        $dash = $dashService->getDashboardData('7d');
        $recvDeltaCents = (int) round(((float) ($dash['summary']['customer_receivables'] ?? 0)) * 100) - $baseReceivableCents;
        $payDeltaCents = (int) round(((float) ($dash['summary']['supplier_payables'] ?? 0)) * 100) - $basePayableCents;
        assertFin(
            $recvDeltaCents === 10000 && $payDeltaCents === 35400,
            'Dashboard receivables (100.00) and payables (354.00) account for payments and returns'
        );

        // Expense creation, validation & filtering
        $expCatId = (int) $pdo->query('SELECT id FROM expense_categories LIMIT 1')->fetchColumn();
        ob_start();
        $expCtrl->store(new Request('POST', '/api/v1/expenses', [], [
            'expense_category_id' => $expCatId,
            'expense_date' => $today,
            'title' => 'Electricity Bill',
            'amount' => '1200.00',
            'gst_amount' => '216.00',
            'payment_method' => 'upi',
        ]));
        $expOut = json_decode(ob_get_clean(), true);
        assertFin(($expOut['data']['total_amount'] ?? '') === '1416.00', 'Expense created with decimal-safe total 1416.00');

        throw new FinTestRollback();
    });
} catch (FinTestRollback $ignored) {
    // Expected rollback
}

$leftover = (int) Database::connect()->query("SELECT COUNT(*) FROM products WHERE sku = 'FIN-TEST-01'")->fetchColumn();
assertFin($leftover === 0, 'Phase 11 test fixtures rolled back cleanly');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
