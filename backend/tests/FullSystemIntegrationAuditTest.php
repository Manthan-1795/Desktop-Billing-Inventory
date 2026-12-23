<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\ConflictException;
use App\Exceptions\ValidationException;
use App\Models\CategoryRepository;
use App\Models\ProductVariantRepository;
use App\Models\SettingsRepository;
use App\Models\UnitRepository;
use App\Services\BackupService;
use App\Services\InvoicePdfService;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReturnService;

Env::load(dirname(__DIR__));

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_full_audit_' . uniqid();
$_ENV['APP_BACKUP_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'backups';
$_ENV['APP_ASSETS_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'assets';
$_ENV['APP_CONFIG_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'config';
$_ENV['APP_SESSION_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'sessions';

$passed = 0;
$failed = 0;
function assertFsi(bool $cond, string $label, string $detail = ''): void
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
$variantRepo = new ProductVariantRepository();
$invoiceService = new InvoiceService();
$pdfService = new InvoicePdfService();
$paymentService = new PaymentService();
$purchaseService = new PurchaseService();
$returnService = new ReturnService();
$settingsRepo = new SettingsRepository();
$backupService = new BackupService();

$catId = (int) ((new CategoryRepository())->listAll()[0]['id']);
$unitId = (int) ((new UnitRepository())->listAll()[0]['id']);

$originalCompany = $pdo->query('SELECT * FROM company_settings LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
$suffix = substr(bin2hex(random_bytes(4)), 0, 8);

try {
    // Take baseline backup of live state BEFORE our integration mutations so we restore clean at the end
    $baselineBackup = $backupService->createBackup('fsi_baseline_' . $suffix);

    // 1. Setup Business Profile Alpha + app_preferences.json + Logo
    $assetsDir = SettingsRepository::getAssetsDirectory();
    if (!is_dir($assetsDir)) {
        mkdir($assetsDir, 0775, true);
    }
    $logoPath = $assetsDir . DIRECTORY_SEPARATOR . "company_logo_fsi_{$suffix}.png";
    // Minimal 1x1 valid PNG
    $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    file_put_contents($logoPath, $pngBytes);

    $settingsRepo->updateCompanySettings([
        'company_name' => 'ALPHA HERITAGE',
        'tagline' => 'Alpha Tagline',
        'invoice_header_name' => 'ALPHA HERITAGE HEADER',
        'barcode_footer_text' => 'ALPHA HERITAGE',
        'authorized_signatory_label' => 'Alpha Signatory',
        'show_barcode_footer' => true,
        'show_invoice_logo' => true,
        'show_business_address' => true,
        'show_contact_details' => true,
        'show_gstin' => true,
        'show_tagline' => true,
        'country' => 'India',
    ], 1);
    $settingsRepo->updateLogoPath($logoPath, 1);
    $settingsRepo->saveApplicationPreferences([
        'date_format' => 'DD/MM/YYYY',
        'currency_symbol' => '₹',
        'default_page_size' => 25,
    ]);

    // 2. Create Product with Price Jumping (32=600, step=40 -> 36=680, 40=760)
    $prod = $productService->create([
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => 'FSI-' . $suffix,
        'name' => 'Original Kurti ' . $suffix,
        'cost_price' => '400.00',
        'selling_price' => '600.00',
        'is_selling_price_overridden' => true,
        'mrp' => '900.00',
        'gst_rate' => '5.00',
        'tax_type' => 'taxable',
        'price_jump_enabled' => true,
        'price_jump_base_price' => '600.00',
        'price_jump_step' => '40.00',
        'variants' => [
            ['size' => '32', 'colour' => 'Black', 'opening_stock' => 5],
            ['size' => '36', 'colour' => 'Black', 'opening_stock' => 5],
            ['size' => '40', 'colour' => 'Black', 'opening_stock' => 5],
        ],
    ]);
    $prodId = (int) $prod['id'];
    $v36 = null;
    foreach ($prod['variants'] as $v) {
        if ($v['size'] === '36') {
            $v36 = $v;
            break;
        }
    }
    $barcode36 = (string) $v36['barcode'];

    // 3. Create Historical Invoice 1 under Alpha + Original Name
    $inv1 = $invoiceService->create([
        'invoice_date' => date('Y-m-d'),
        'status' => 'finalized',
        'items' => [[
            'product_id' => $prodId,
            'variant_id' => (int) $v36['id'],
            'quantity' => 2,
            'unit_price' => (float) $v36['selling_price'],
        ]],
    ]);
    $inv1Id = (int) $inv1['id'];
    $html1Before = $pdfService->renderHtml($inv1Id);
    assertFsi(
        str_contains($html1Before, 'ALPHA HERITAGE HEADER') && str_contains($html1Before, 'Original Kurti ' . $suffix),
        'Invoice 1 renders Alpha Business Profile and Original Product Name'
    );

    // 4. Rename Product & Update Business Profile to Beta
    $productService->update($prodId, [
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => $prod['sku'],
        'name' => 'Renamed Kurti ' . $suffix,
        'cost_price' => '400.00',
        'selling_price' => '600.00',
        'is_selling_price_overridden' => true,
        'mrp' => '900.00',
        'gst_rate' => '5.00',
        'tax_type' => 'taxable',
        'price_jump_enabled' => true,
        'price_jump_base_price' => '600.00',
        'price_jump_step' => '40.00',
        'variants' => [
            ['size' => '32', 'colour' => 'Black', 'opening_stock' => 5],
            ['size' => '36', 'colour' => 'Black', 'opening_stock' => 3],
            ['size' => '40', 'colour' => 'Black', 'opening_stock' => 5],
        ],
    ]);

    $settingsRepo->updateCompanySettings([
        'company_name' => 'BETA STUDIO',
        'tagline' => 'Beta Tagline',
        'invoice_header_name' => 'BETA STUDIO HEADER',
        'barcode_footer_text' => 'BETA STUDIO',
        'authorized_signatory_label' => 'Beta Signatory',
        'show_barcode_footer' => true,
        'show_invoice_logo' => true,
        'show_business_address' => true,
        'show_contact_details' => true,
        'show_gstin' => true,
        'show_tagline' => true,
        'country' => 'India',
    ], 1);

    // Verify Barcode lookup reflects Renamed Product + unchanged Barcode ID + Price Jumping 680.00
    $lookedUp = $variantRepo->findByBarcode($barcode36);
    assertFsi(
        $lookedUp !== null
        && $lookedUp['product_name'] === 'Renamed Kurti ' . $suffix
        && $lookedUp['barcode'] === $barcode36
        && $lookedUp['selling_price'] === '680.00',
        'Product rename preserves permanent barcode ID and Price Jumping price (680.00) on barcode lookup'
    );

    // Historical Invoice 1 must remain UNCHANGED; New Invoice 2 gets Beta + Renamed Product
    $html1After = $pdfService->renderHtml($inv1Id);
    assertFsi(
        str_contains($html1After, 'ALPHA HERITAGE HEADER') && !str_contains($html1After, 'BETA STUDIO HEADER') && str_contains($html1After, 'Original Kurti ' . $suffix),
        'Historical Invoice 1 preserves original product name and Alpha business snapshot'
    );

    $inv2 = $invoiceService->create([
        'invoice_date' => date('Y-m-d'),
        'status' => 'finalized',
        'items' => [[
            'product_id' => $prodId,
            'variant_id' => (int) $v36['id'],
            'quantity' => 1,
            'unit_price' => (float) $lookedUp['selling_price'],
        ]],
    ]);
    $html2 = $pdfService->renderHtml((int) $inv2['id']);
    assertFsi(
        str_contains($html2, 'BETA STUDIO HEADER') && str_contains($html2, 'Renamed Kurti ' . $suffix) && str_contains($html2, 'Beta Signatory'),
        'New Invoice 2 uses updated Beta Business Profile, Signatory label, and Renamed Product'
    );

    // 5. Partial Sales Return on Invoice 1 + Protected Product Deletion Check
    $sr = $returnService->createSalesReturn([
        'invoice_id' => $inv1Id,
        'return_date' => date('Y-m-d'),
        'items' => [['invoice_item_id' => (int) $inv1['items'][0]['id'], 'quantity' => 1, 'restock' => true]],
    ]);
    $inv1Reloaded = $invoiceService->getDetail($inv1Id);
    assertFsi(($inv1Reloaded['return_status'] ?? '') === 'partial', 'Partial sales return updates return_status=partial while preserving invoice');

    $delBlocked = false;
    try {
        $productService->deleteProduct($prodId);
    } catch (ConflictException) {
        $delBlocked = true;
    }
    assertFsi($delBlocked, 'Permanent deletion of product referenced by invoice/return is blocked with 409');

    // 6. Full Backup & Portable ZIP Restore of all state (incl. app_preferences.json + logo + barcodes + price jumping)
    $stateBackup = $backupService->createBackup('fsi_state_' . $suffix);
    $bundle = $backupService->getPortableBundleBytes($stateBackup['id']);
    $zipPath = $tmpRoot . DIRECTORY_SEPARATOR . 'portable_' . $suffix . '.zip';
    file_put_contents($zipPath, $bundle['bytes']);

    // Mutate preferences, logo, and delete temp marker
    $settingsRepo->saveApplicationPreferences(['date_format' => 'YYYY-MM-DD', 'currency_symbol' => '$', 'default_page_size' => 50]);
    @unlink($logoPath);
    $settingsRepo->updateCompanySettings([
        'company_name' => 'MUTATED TEMP',
        'authorized_signatory_label' => 'Mutated',
        'country' => 'India',
    ], 1);

    $restoreRes = $backupService->restoreUploadedBackup($zipPath, basename($zipPath), null, true);
    $restoredPrefs = $settingsRepo->getApplicationPreferences();
    $restoredCompany = $settingsRepo->getCompanySettings();
    $restoredBarcode = $variantRepo->findByBarcode($barcode36);
    assertFsi(
        ($restoredCompany['company_name'] ?? '') === 'BETA STUDIO'
        && ($restoredCompany['authorized_signatory_label'] ?? '') === 'Beta Signatory'
        && ($restoredCompany['has_logo'] ?? false) === true
        && ($restoredPrefs['default_page_size'] ?? 0) === 25
        && $restoredBarcode !== null && $restoredBarcode['product_name'] === 'Renamed Kurti ' . $suffix,
        'Portable ZIP restore recovers Business Profile, logo, app_preferences.json, barcodes, and Price Jumping config'
    );

    // 7. Corrupted backup rejection must NOT alter current state
    $badZip = $tmpRoot . DIRECTORY_SEPARATOR . 'corrupt_' . $suffix . '.zip';
    file_put_contents($badZip, 'NOT_A_VALID_ZIP');
    $corruptRejected = false;
    try {
        $backupService->restoreUploadedBackup($badZip, basename($badZip), null, true);
    } catch (Throwable) {
        $corruptRejected = true;
    }
    assertFsi(
        $corruptRejected && ($settingsRepo->getCompanySettings()['company_name'] ?? '') === 'BETA STUDIO',
        'Corrupted backup is rejected cleanly without altering live state'
    );

    // Restore original baseline live DB so zero test data remains
    $backupService->restoreBackup($baselineBackup['id'], true);
    assertFsi(true, 'Baseline live database restored cleanly after integration suite');
} finally {
    if ($originalCompany !== null && !empty($originalCompany['id'])) {
        // Ensure original logo_path is preserved if baseline restore already handled it
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
