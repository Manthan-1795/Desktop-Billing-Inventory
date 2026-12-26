<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\PurchaseController;
use App\Exceptions\ConflictException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Models\CategoryRepository;
use App\Models\ProductRepository;
use App\Models\PurchaseRepository;
use App\Models\SupplierRepository;
use App\Models\UnitRepository;
use App\Services\DashboardService;
use App\Services\GstCalculator;
use App\Services\ProductService;
use App\Services\PurchaseService;

Env::load(dirname(__DIR__));

final class PurchaseTestRollback extends RuntimeException
{
}

$passed = 0;
$failed = 0;

function assertPur(bool $cond, string $label): void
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

// 1. GstCalculator unit tests (exclusive, inclusive, intra-state, inter-state, discount)
$intraExcl = GstCalculator::calculate([
    ['quantity' => 2, 'unit_price' => '100.00', 'discount_percent' => '10.00', 'gst_rate' => '18.00', 'tax_type' => 'taxable', 'is_tax_inclusive' => false],
], 'intra_state');
assertPur(
    $intraExcl['subtotal'] === '200.00'
    && $intraExcl['discount_amount'] === '20.00'
    && $intraExcl['taxable_amount'] === '180.00'
    && $intraExcl['cgst_amount'] === '16.20'
    && $intraExcl['sgst_amount'] === '16.20'
    && $intraExcl['igst_amount'] === '0.00'
    && $intraExcl['total_amount'] === '212.40',
    'GST intra-state exclusive with discount calculates CGST/SGST accurately'
);

$interIncl = GstCalculator::calculate([
    ['quantity' => 1, 'unit_price' => '118.00', 'discount_percent' => '0.00', 'gst_rate' => '18.00', 'tax_type' => 'taxable', 'is_tax_inclusive' => true],
], 'inter_state');
assertPur(
    $interIncl['taxable_amount'] === '100.00'
    && $interIncl['igst_amount'] === '18.00'
    && $interIncl['cgst_amount'] === '0.00'
    && $interIncl['total_amount'] === '118.00',
    'GST inter-state inclusive extracts taxable amount and IGST accurately'
);

// 2. Controller validation checks (empty items, negative price, invalid qty)
$purService = new PurchaseService();
$purCtrl = new PurchaseController($purService);

$emptyItemsErr = false;
try {
    $purService->create(['supplier_id' => 1, 'purchase_date' => '2026-12-18', 'items' => []]);
} catch (ValidationException $e) {
    $emptyItemsErr = true;
}
assertPur($emptyItemsErr, 'Empty purchase items rejected with 422');

$badQtyErr = false;
try {
    $purCtrl->store(new Request('POST', '/api/v1/purchases', [], [
        'supplier_id' => 1,
        'purchase_date' => '2026-12-18',
        'items' => [['product_id' => 1, 'quantity' => '0', 'unit_cost' => '-5.00']],
    ]));
} catch (ValidationException $e) {
    $badQtyErr = $e->getStatusCode() === 422;
}
assertPur($badQtyErr, 'Invalid quantity and negative price rejected with 422');

// 3. Full transactional integration tests
$catRepo = new CategoryRepository();
$unitRepo = new UnitRepository();
$suppRepo = new SupplierRepository();
$prodRepo = new ProductRepository();
$prodService = new ProductService();
$purRepo = new PurchaseRepository();
$dashService = new DashboardService();

try {
    Database::transaction(static function (PDO $pdo) use (
        $catRepo,
        $unitRepo,
        $suppRepo,
        $prodRepo,
        $prodService,
        $purService,
        $purRepo,
        $dashService
    ): void {
        $catId = (int) $catRepo->listAll()[0]['id'];
        $unitId = (int) $unitRepo->listAll()[0]['id'];
        $baseDash = $dashService->getDashboardData('7d');
        $baseMonthPurchasesCents = (int) round(((float) ($baseDash['summary']['month_purchases'] ?? 0)) * 100);

        $suppId = $suppRepo->create([
            'name' => 'Purchase Test Supplier',
            'contact_person' => null,
            'phone' => '9876500001',
            'email' => null,
            'gstin' => null,
            'state_name' => 'Maharashtra',
            'state_code' => '27',
            'address' => 'Pune',
            'is_active' => true,
            'notes' => null,
        ]);

        $prod = $prodService->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => 'PUR-TEST-01',
            'name' => 'Test Copper Wire',
            'cost_price' => '100.00',
            'selling_price' => '140.00',
            'gst_rate' => '18.00',
            'tax_type' => 'taxable',
            'opening_stock' => 10,
        ]);
        $prodId = (int) $prod['id'];

        // Draft purchase must NOT increase stock
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $draft = $purService->create([
            'supplier_id' => $suppId,
            'supplier_invoice_number' => 'SUP-001',
            'purchase_date' => $today,
            'status' => 'draft',
            'items' => [
                ['product_id' => $prodId, 'quantity' => 5, 'unit_cost' => '100.00'],
            ],
        ]);
        $draftId = (int) $draft['id'];
        assertPur($draft['status'] === 'draft' && $draft['total_amount'] === '590.00', 'Draft purchase created with authoritative GST total 590.00');
        assertPur((string) $prodRepo->findById($prodId)['current_stock'] === '10', 'Draft purchase does not alter product stock');

        // Edit draft purchase
        $edited = $purService->updateDraft($draftId, [
            'supplier_id' => $suppId,
            'supplier_invoice_number' => 'SUP-001-REV',
            'purchase_date' => $today,
            'items' => [
                ['product_id' => $prodId, 'quantity' => 4, 'unit_cost' => '100.00'],
            ],
        ]);
        assertPur($edited['total_amount'] === '472.00' && count($edited['items']) === 1, 'Draft purchase can be edited');

        // Receive draft purchase -> stock becomes 14, movement created
        $received = $purService->receiveDraft($draftId);
        assertPur($received['status'] === 'received', 'Draft purchase transitions to received');
        assertPur((string) $prodRepo->findById($prodId)['current_stock'] === '14', 'Receiving purchase increases product stock to 14');
        assertPur(count($received['stock_movements']) === 1 && $received['stock_movements'][0]['movement_type'] === 'purchase', 'Receiving purchase creates stock_movements row');

        // Duplicate receiving prevented
        $dupReceive = false;
        try {
            $purService->receiveDraft($draftId);
        } catch (ConflictException $e) {
            $dupReceive = $e->getStatusCode() === 409;
        }
        assertPur($dupReceive, 'Duplicate receiving blocked with 409 ConflictException');

        // Editing received purchase blocked
        $editBlocked = false;
        try {
            $purService->updateDraft($draftId, [
                'supplier_id' => $suppId,
                'purchase_date' => $today,
                'items' => [['product_id' => $prodId, 'quantity' => 1, 'unit_cost' => '100.00']],
            ]);
        } catch (ConflictException $e) {
            $editBlocked = $e->getStatusCode() === 409;
        }
        assertPur($editBlocked, 'Editing received purchase blocked with 409 ConflictException');

        // Listing, filtering & dashboard compatibility
        $list = $purService->list(['search' => 'SUP-001-REV', 'status' => 'received', 'page' => 1, 'per_page' => 10]);
        assertPur(count($list['items']) === 1, 'Purchase search, status filter, and pagination work');

        $dash = $dashService->getDashboardData('7d');
        $monthPurchasesDeltaCents = (int) round(((float) ($dash['summary']['month_purchases'] ?? 0)) * 100) - $baseMonthPurchasesCents;
        assertPur($monthPurchasesDeltaCents === 47200 && count($dash['recent_purchases']) >= 1, 'Dashboard reflects monthly purchase total and recent purchases');

        // Cancel received purchase -> reverses stock back to 10 via purchase_cancel movement
        $cancelled = $purService->cancel($draftId);
        assertPur($cancelled['status'] === 'cancelled', 'Received purchase cancelled');
        assertPur((string) $prodRepo->findById($prodId)['current_stock'] === '10', 'Cancelling purchase reverses stock back to 10');
        assertPur(count($cancelled['stock_movements']) === 2 && $cancelled['stock_movements'][1]['movement_type'] === 'purchase_cancel', 'Cancellation appends purchase_cancel movement');

        $bill = [
            'supplier_id' => $suppId,
            'supplier_invoice_number' => ' SUP-001-REV ',
            'purchase_date' => $today,
            'items' => [['product_id' => $prodId, 'quantity' => 2, 'unit_cost' => '100.00']],
        ];
        $pending = $purService->create($bill + ['status' => 'draft']);
        $pendingId = (int) $pending['id'];
        $blocked = false;
        try {
            $purService->create(array_replace($bill, ['supplier_invoice_number' => 'SUP-001-REV']));
        } catch (ConflictException $e) {
            $blocked = true;
        }
        assertPur($blocked, 'Supplier invoice references are trimmed and reserved by active drafts, but released on cancellation');
        $bill['payment'] = ['payment_date' => $today, 'payment_method' => 'upi', 'amount' => '300.00'];
        $blocked = false;
        try {
            $purService->receiveDraft($pendingId, $bill + ['notes' => 'Must roll back']);
        } catch (\App\Exceptions\ValidationException $e) {
            $blocked = true;
        }
        $preserved = $purService->getDetail($pendingId);
        assertPur($blocked && $preserved['status'] === 'draft' && empty($preserved['notes'])
            && count($preserved['stock_movements']) === 0 && (int) $prodRepo->findById($prodId)['current_stock'] === 10,
            'Overpayment rolls back edits, receipt, ledger and stock together');
        $bill['payment']['amount'] = '36.00';
        $paid = $purService->receiveDraft($pendingId, $bill);
        assertPur($paid['status'] === 'received' && $paid['paid_amount'] === '36.00'
            && $paid['balance_amount'] === '200.00' && $paid['payment_status'] === 'partial'
            && count($paid['stock_movements']) === 1, 'Draft edits, receipt and supplier payment commit together');
        $bill['payment']['amount'] = '236.00';
        $bill['supplier_invoice_number'] = 'SUP-002';
        $full = $purService->create($bill);
        assertPur($full['payment_status'] === 'paid' && $full['balance_amount'] === '0.00'
            && (int) $prodRepo->findById($prodId)['current_stock'] === 14, 'A fully paid receipt adds its stock once');

        throw new PurchaseTestRollback();
    });
} catch (PurchaseTestRollback $ignored) {
    // Expected rollback
}

$leftover = (int) Database::connect()->query("SELECT COUNT(*) FROM products WHERE sku = 'PUR-TEST-01'")->fetchColumn();
assertPur($leftover === 0, 'Purchase test fixtures rolled back cleanly');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
