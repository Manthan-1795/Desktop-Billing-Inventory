<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\InvoiceController;
use App\Exceptions\ConflictException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Models\CategoryRepository;
use App\Models\CustomerRepository;
use App\Models\ProductRepository;
use App\Models\UnitRepository;
use App\Services\DashboardService;
use App\Services\InvoicePdfService;
use App\Services\InvoiceService;
use App\Services\ProductService;

Env::load(dirname(__DIR__));

final class InvoiceTestRollback extends RuntimeException
{
}

$passed = 0;
$failed = 0;

function assertInvTest(bool $cond, string $label): void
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

$invService = new InvoiceService();
$invCtrl = new InvoiceController($invService);
$pdfService = new InvoicePdfService();
$catRepo = new CategoryRepository();
$unitRepo = new UnitRepository();
$custRepo = new CustomerRepository();
$prodRepo = new ProductRepository();
$prodService = new ProductService();
$dashService = new DashboardService();

// 1. Validation checks: empty items, invalid qty, negative price, invalid customer
$emptyErr = false;
try {
    $invService->create(['invoice_date' => '2026-12-18', 'items' => []]);
} catch (ValidationException $e) {
    $emptyErr = true;
}
assertInvTest($emptyErr, 'Empty invoice items rejected with 422');

$badItemErr = false;
try {
    $invCtrl->store(new Request('POST', '/api/v1/invoices', [], [
        'invoice_date' => '2026-12-18',
        'items' => [['product_id' => 1, 'quantity' => '0', 'unit_price' => '-10.00']],
    ]));
} catch (ValidationException $e) {
    $badItemErr = $e->getStatusCode() === 422;
}
assertInvTest($badItemErr, 'Invalid quantity and negative price rejected with 422');

$badCustErr = false;
try {
    $invService->create([
        'customer_id' => 9999999,
        'invoice_date' => '2026-12-18',
        'items' => [['product_id' => 1, 'quantity' => '1.000', 'unit_price' => '10.00']],
    ]);
} catch (ValidationException $e) {
    $badCustErr = $e->getStatusCode() === 422;
}
assertInvTest($badCustErr, 'Non-existent customer rejected with 422');

// 2. Path safety check on PDF filename sanitization
$safeName = InvoicePdfService::sanitizeFilename('../../etc/passwd?INV-001');
assertInvTest(!str_contains($safeName, '..') && !str_contains($safeName, '/'), 'PDF filename sanitization prevents path traversal');

// 3. Full transactional integration tests
$tmpPdfDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_test_pdfs_' . uniqid();
$_ENV['APP_PDF_DIR'] = $tmpPdfDir;

try {
    Database::transaction(static function (PDO $pdo) use (
        $catRepo,
        $unitRepo,
        $custRepo,
        $prodRepo,
        $prodService,
        $invService,
        $pdfService,
        $dashService
    ): void {
        $catId = (int) $catRepo->listAll()[0]['id'];
        $unitId = (int) $unitRepo->listAll()[0]['id'];

        $custId = $custRepo->create([
            'name' => 'Invoice Test Buyer',
            'phone' => '9876500099',
            'email' => null,
            'gstin' => '27AAPFU0939F1ZV',
            'state_name' => 'Maharashtra',
            'state_code' => '27',
            'billing_address' => 'Pune',
            'shipping_address' => 'Pune',
            'is_active' => true,
            'notes' => null,
        ]);

        $taxableProd = $prodService->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => 'INV-TEST-01',
            'name' => 'Original Product Name',
            'hsn_code' => '8471',
            'cost_price' => '100.00',
            'selling_price' => '200.00',
            'gst_rate' => '18.00',
            'tax_type' => 'taxable',
            'opening_stock' => 10,
        ]);
        $taxableId = (int) $taxableProd['id'];

        $exemptProd = $prodService->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => 'INV-TEST-EX',
            'name' => 'Exempt Item',
            'cost_price' => '50.00',
            'selling_price' => '100.00',
            'gst_rate' => '18.00',
            'tax_type' => 'exempt',
            'opening_stock' => 5,
        ]);
        $exemptId = (int) $exemptProd['id'];

        $today = (new DateTimeImmutable('today'))->format('Y-m-d');

        // Draft invoice must NOT deduct stock
        $draft = $invService->create([
            'customer_id' => $custId,
            'invoice_date' => $today,
            'supply_type' => 'intra_state',
            'status' => 'draft',
            'items' => [
                ['product_id' => $taxableId, 'quantity' => 2, 'unit_price' => '200.00', 'discount_percent' => '10.00'],
                ['product_id' => $exemptId, 'quantity' => 1, 'unit_price' => '100.00'],
            ],
        ]);
        $draftId = (int) $draft['id'];
        assertInvTest($draft['status'] === 'draft' && str_starts_with($draft['invoice_number'], 'DRF-'), 'Draft invoice created with DRF- number');
        assertInvTest((string) $prodRepo->findById($taxableId)['current_stock'] === '10', 'Draft invoice does not deduct stock');
        assertInvTest($draft['cgst_amount'] === '0.00' && $draft['sgst_amount'] === '0.00'
            && $draft['total_amount'] === '460.00' && $draft['discount_amount'] === '40.00',
            'Product tax settings do not change draft prices or discounts');

        // Edit draft invoice (inter-state + inclusive)
        $edited = $invService->updateDraft($draftId, [
            'customer_id' => $custId,
            'invoice_date' => $today,
            'supply_type' => 'inter_state',
            'is_tax_inclusive' => true,
            'items' => [
                ['product_id' => $taxableId, 'quantity' => 2, 'unit_price' => '118.00', 'gst_rate' => '28.00', 'is_tax_inclusive' => true],
            ],
        ]);
        assertInvTest($edited['taxable_amount'] === '236.00' && $edited['igst_amount'] === '0.00'
            && $edited['total_amount'] === '236.00' && $edited['items'][0]['gst_rate'] === '0.00',
            'Neither interstate nor explicit line-level tax overrides affect draft edits');

        // Simulate a previously saved draft whose total included a surcharge.
        $lineId = $edited['items'][0]['id'];
        $pdo->prepare("UPDATE invoices SET igst_amount=42.48, total_amount=278.48, balance_amount=278.48,
            supply_type='inter_state' WHERE id=?")->execute([$draftId]);
        $pdo->prepare("UPDATE invoice_items SET gst_rate=18, igst_rate=18, igst_amount=42.48,
            tax_type='taxable', line_total=278.48 WHERE id=?")->execute([$lineId]);
        $preview = $invService->getDetail($draftId);
        assertInvTest($preview['total_amount'] === '236.00' && $preview['items'][0]['line_total'] === '236.00'
            && $preview['balance_amount'] === '236.00', 'Legacy drafts preview the current selling price');
        $list = $invService->list(['status' => 'draft', 'search' => $draft['invoice_number']]);
        assertInvTest($list['items'][0]['total_amount'] === '236.00'
            && $pdo->query("SELECT total_amount FROM invoices WHERE id=$draftId")->fetchColumn() === '278.48',
            'Draft listing previews the price without writing on read');

        // Finalize draft -> assigns sequential INV- number and deducts stock
        $finalized = $invService->finalizeDraft($draftId);
        assertInvTest($finalized['status'] === 'finalized' && str_starts_with($finalized['invoice_number'], 'INV-'), 'Finalization assigns sequential INV- number');
        assertInvTest($finalized['total_amount'] === '236.00' && $finalized['balance_amount'] === '236.00'
            && $finalized['igst_amount'] === '0.00' && $finalized['items'][0]['tax_type'] === 'non_gst'
            && $finalized['items'][0]['id'] === $lineId && $finalized['items'][0]['line_total'] === '236.00',
            'Finalizing a legacy draft removes tax and preserves the line ID');
        assertInvTest((string) $prodRepo->findById($taxableId)['current_stock'] === '8', 'Finalization deducts product stock to 8');
        assertInvTest(count($finalized['stock_movements']) === 1 && $finalized['stock_movements'][0]['movement_type'] === 'sale', 'Finalization records sale movement');

        // Duplicate finalization prevented
        $dupFin = false;
        try {
            $invService->finalizeDraft($draftId);
        } catch (ConflictException $e) {
            $dupFin = $e->getStatusCode() === 409;
        }
        assertInvTest($dupFin, 'Duplicate finalization blocked with 409');

        // Editing finalized invoice prevented
        $editBlocked = false;
        try {
            $invService->updateDraft($draftId, [
                'customer_id' => $custId,
                'invoice_date' => $today,
                'items' => [['product_id' => $taxableId, 'quantity' => 1, 'unit_price' => '100.00']],
            ]);
        } catch (ConflictException $e) {
            $editBlocked = $e->getStatusCode() === 409;
        }
        assertInvTest($editBlocked, 'Editing finalized invoice blocked with 409');

        // Negative stock prevention on finalization
        $negStockBlocked = false;
        try {
            $invService->create([
                'customer_id' => $custId,
                'invoice_date' => $today,
                'status' => 'finalized',
                'items' => [['product_id' => $taxableId, 'quantity' => 50, 'unit_price' => '200.00']],
            ]);
        } catch (ValidationException $e) {
            $negStockBlocked = $e->getStatusCode() === 422;
        }
        assertInvTest($negStockBlocked, 'Finalizing invoice exceeding stock blocked with 422');

        // Historical snapshot preservation after product edit
        $prodService->update($taxableId, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => 'INV-TEST-01-NEW',
            'name' => 'Renamed Product',
            'cost_price' => '100.00',
            'selling_price' => '999.00',
        ]);
        $reloadedInv = $invService->getDetail($draftId);
        assertInvTest($reloadedInv['items'][0]['product_name'] === 'Original Product Name', 'Historical invoice item snapshot preserved after product edit');

        // Offline PDF generation & storage
        $html = $pdfService->renderHtml($draftId);
        assertInvTest(!preg_match('/GST|Taxable|Tax Invoice|Supply:|HSN/i', strip_tags($html))
            && str_contains($html, '236.00') && str_contains($html, 'Original Product Name'),
            'Print and PDF template show the sale total without tax fields');
        $pdf = $pdfService->generateAndStore($draftId);
        assertInvTest(
            str_starts_with($pdf['bytes'], '%PDF-') && is_file($pdf['path']),
            'Offline Dompdf generates valid PDF and stores outside install dir'
        );

        // Dashboard compatibility
        $dash = $dashService->getDashboardData('7d');
        assertInvTest($dash['summary']['today_sales'] === '236.00' && $dash['summary']['today_invoice_count'] === 1, 'Dashboard reflects finalized invoice in today_sales');

        // Cancellation restores stock via invoice_cancel movement
        $cancelled = $invService->cancel($draftId, 'Test cancellation');
        assertInvTest($cancelled['status'] === 'cancelled', 'Finalized invoice cancelled');
        assertInvTest((string) $prodRepo->findById($taxableId)['current_stock'] === '10', 'Cancellation restores stock to 10');
        assertInvTest(count($cancelled['stock_movements']) === 2 && $cancelled['stock_movements'][1]['movement_type'] === 'invoice_cancel', 'Cancellation appends invoice_cancel movement');

        $historic = $invService->create([
            'invoice_date' => $today,
            'items' => [['product_id' => $taxableId, 'quantity' => 1, 'unit_price' => '500.00', 'gst_rate' => '18.00']],
        ]);
        $historyId = (int) $historic['id'];
        assertInvTest($historic['total_amount'] === '500.00' && $historic['balance_amount'] === '500.00'
            && $historic['items'][0]['line_total'] === '500.00', 'A 500 rupee product remains 500 at checkout');
        $pdo->prepare('UPDATE invoices SET total_amount=590, balance_amount=590, cgst_amount=45, sgst_amount=45 WHERE id=?')
            ->execute([$historyId]);
        $pdo->prepare("UPDATE invoice_items SET tax_type='taxable', gst_rate=18, cgst_amount=45, sgst_amount=45,
            line_total=590 WHERE invoice_id=?")->execute([$historyId]);
        $reprint = $pdfService->renderHtml($historyId);
        assertInvTest($invService->getDetail($historyId)['total_amount'] === '590.00'
            && str_contains($reprint, '590.00') && str_contains($reprint, '90.00')
            && !preg_match('/GST|Taxable|Supply:/i', strip_tags($reprint)),
            'Reprinting issued sales retains the original total and explains the difference');
        throw new InvoiceTestRollback();
    });
} catch (InvoiceTestRollback $ignored) {
    // Expected rollback
}

// Cleanup temporary PDF directory
if (is_dir($tmpPdfDir)) {
    foreach (glob($tmpPdfDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpPdfDir);
}
unset($_ENV['APP_PDF_DIR']);

$leftover = (int) Database::connect()->query("SELECT COUNT(*) FROM products WHERE sku LIKE 'INV-TEST-%'")->fetchColumn();
assertInvTest($leftover === 0, 'Invoice test fixtures rolled back cleanly');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
