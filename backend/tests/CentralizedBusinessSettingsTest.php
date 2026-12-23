<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\SettingsController;
use App\Exceptions\ForbiddenException;
use App\Exceptions\UnauthorizedException;
use App\Http\Request;
use App\Models\SettingsRepository;
use App\Services\AuthService;
use App\Services\InvoicePdfService;
use App\Services\InvoiceService;

Env::load(dirname(__DIR__));

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_cbs_' . uniqid();
$_ENV['APP_SESSION_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'sessions';

$passed = 0;
$failed = 0;

function assertCbs(bool $cond, string $label): void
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

$pdo = Database::connect();
$authService = new AuthService();
$settingsRepo = new SettingsRepository();
$settingsCtrl = new SettingsController($settingsRepo);
$invoiceService = new InvoiceService();
$invoicePdfService = new InvoicePdfService();

$originalCompany = $pdo->query('SELECT * FROM company_settings LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
$createdInvoiceIds = [];
$createdUserIds = [];

try {
    // 1. Unauthenticated access to business-profile blocked
    $got401 = false;
    try {
        $settingsCtrl->getBusinessProfile(new Request('GET', '/api/v1/settings/business-profile'));
    } catch (UnauthorizedException $e) {
        $got401 = $e->getStatusCode() === 401;
    }
    assertCbs($got401, 'Unauthenticated GET /settings/business-profile returns 401');

    // Create temp admin and staff users for role testing
    $adminRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE slug = 'admin' LIMIT 1")->fetchColumn() ?: 0);
    $staffRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE slug != 'admin' LIMIT 1")->fetchColumn() ?: 0);
    if ($adminRoleId === 0) {
        $pdo->exec("INSERT INTO roles (name, slug, is_system) VALUES ('Administrator', 'admin', 1)");
        $adminRoleId = (int) $pdo->lastInsertId();
    }
    if ($staffRoleId === 0) {
        $pdo->exec("INSERT INTO roles (name, slug, is_system) VALUES ('Staff', 'staff', 1)");
        $staffRoleId = (int) $pdo->lastInsertId();
    }

    $suffix = substr(bin2hex(random_bytes(4)), 0, 8);
    $hash = password_hash('TestPass123!', PASSWORD_BCRYPT);
    $pdo->prepare(
        'INSERT INTO users (role_id, full_name, username, email, password_hash, is_active)
         VALUES (:rid, :fn, :un, :em, :ph, 1)'
    )->execute([
        'rid' => $adminRoleId,
        'fn' => 'CBS Admin ' . $suffix,
        'un' => 'cbs_admin_' . $suffix,
        'em' => 'cbs_admin_' . $suffix . '@local.test',
        'ph' => $hash,
    ]);
    $adminId = (int) $pdo->lastInsertId();
    $createdUserIds[] = $adminId;

    $pdo->prepare(
        'INSERT INTO users (role_id, full_name, username, email, password_hash, is_active)
         VALUES (:rid, :fn, :un, :em, :ph, 1)'
    )->execute([
        'rid' => $staffRoleId,
        'fn' => 'CBS Staff ' . $suffix,
        'un' => 'cbs_staff_' . $suffix,
        'em' => 'cbs_staff_' . $suffix . '@local.test',
        'ph' => $hash,
    ]);
    $staffId = (int) $pdo->lastInsertId();
    $createdUserIds[] = $staffId;

    $adminSession = $authService->login('cbs_admin_' . $suffix, 'TestPass123!');
    $staffSession = $authService->login('cbs_staff_' . $suffix, 'TestPass123!');
    $adminHeaders = ['authorization' => 'Bearer ' . $adminSession['token']];
    $staffHeaders = ['authorization' => 'Bearer ' . $staffSession['token']];

    // 2. Non-admin user can read business-profile but cannot update company settings
    $staffGetReq = new Request('GET', '/api/v1/settings/business-profile', [], [], [], $staffHeaders);
    ob_start();
    $settingsCtrl->getBusinessProfile($staffGetReq);
    $staffJson = json_decode((string) ob_get_clean(), true);
    assertCbs(($staffJson['success'] ?? false) === true && !isset($staffJson['data']['logo_path']), 'Staff user can read business-profile without logo_path');

    $got403 = false;
    try {
        $staffPutReq = new Request('PUT', '/api/v1/settings/company', [], ['company_name' => 'HACKED'], [], $staffHeaders);
        $settingsCtrl->updateCompany($staffPutReq);
    } catch (ForbiddenException $e) {
        $got403 = $e->getStatusCode() === 403;
    }
    assertCbs($got403, 'Non-admin PUT /settings/company returns 403');

    // 3. Admin updates centralized business profile
    $alphaPayload = [
        'company_name' => 'ALPHA CLOTHING HOUSE',
        'tagline' => 'Alpha Quality Textiles',
        'invoice_header_name' => 'ALPHA TAX HEADER',
        'barcode_footer_text' => 'ALPHA FOOTER',
        'show_barcode_footer' => true,
        'show_invoice_logo' => true,
        'show_business_address' => true,
        'show_contact_details' => true,
        'show_gstin' => true,
        'show_tagline' => true,
        'country' => 'India',
    ];
    $adminPutAlpha = new Request('PUT', '/api/v1/settings/company', [], $alphaPayload, [], $adminHeaders);
    ob_start();
    $settingsCtrl->updateCompany($adminPutAlpha);
    $alphaRes = json_decode((string) ob_get_clean(), true);
    assertCbs(
        ($alphaRes['data']['company_name'] ?? '') === 'ALPHA CLOTHING HOUSE'
        && ($alphaRes['data']['barcode_footer_text'] ?? '') === 'ALPHA FOOTER'
        && ($alphaRes['data']['invoice_header_name'] ?? '') === 'ALPHA TAX HEADER',
        'Admin update persists centralized business profile fields'
    );

    // 4. Create Invoice 1 under Alpha settings, then update Settings to Beta, then create Invoice 2
    $variantRow = $pdo->query(
        'SELECT pv.id AS variant_id, pv.product_id, pv.current_stock, p.selling_price
         FROM product_variants pv
         INNER JOIN products p ON p.id = pv.product_id
         WHERE pv.is_active = 1 AND p.is_active = 1 AND pv.current_stock >= 2
         LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);

    if ($variantRow) {
        $inv1 = $invoiceService->create([
            'invoice_date' => date('Y-m-d'),
            'status' => 'draft',
            'items' => [[
                'product_id' => (int) $variantRow['product_id'],
                'variant_id' => (int) $variantRow['variant_id'],
                'quantity' => 1,
                'unit_price' => (float) $variantRow['selling_price'],
            ]],
        ]);
        $createdInvoiceIds[] = (int) $inv1['id'];

        $betaPayload = [
            'company_name' => 'BETA FASHION STUDIO',
            'tagline' => 'Beta Couture',
            'invoice_header_name' => 'BETA TAX HEADER',
            'barcode_footer_text' => 'BETA FOOTER',
            'show_barcode_footer' => false,
            'show_invoice_logo' => true,
            'show_business_address' => true,
            'show_contact_details' => true,
            'show_gstin' => true,
            'show_tagline' => true,
            'country' => 'India',
        ];
        $adminPutBeta = new Request('PUT', '/api/v1/settings/company', [], $betaPayload, [], $adminHeaders);
        ob_start();
        $settingsCtrl->updateCompany($adminPutBeta);
        ob_end_clean();

        $inv2 = $invoiceService->create([
            'invoice_date' => date('Y-m-d'),
            'status' => 'draft',
            'items' => [[
                'product_id' => (int) $variantRow['product_id'],
                'variant_id' => (int) $variantRow['variant_id'],
                'quantity' => 1,
                'unit_price' => (float) $variantRow['selling_price'],
            ]],
        ]);
        $createdInvoiceIds[] = (int) $inv2['id'];

        $html1 = $invoicePdfService->renderHtml((int) $inv1['id']);
        $html2 = $invoicePdfService->renderHtml((int) $inv2['id']);

        assertCbs(
            str_contains($html1, 'ALPHA TAX HEADER') && !str_contains($html1, 'BETA TAX HEADER'),
            'Historical Invoice 1 preserves Alpha business snapshot after Settings update'
        );
        assertCbs(
            str_contains($html2, 'BETA TAX HEADER') && str_contains($html2, 'Beta Couture'),
            'Newly created Invoice 2 uses updated Beta business settings'
        );
    } else {
        echo "[SKIP] No active variant with stock >= 2 available for invoice snapshot test\n";
    }
} finally {
    foreach ($createdInvoiceIds as $invId) {
        $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = :id')->execute(['id' => $invId]);
        $pdo->prepare('DELETE FROM invoices WHERE id = :id')->execute(['id' => $invId]);
    }
    if ($originalCompany !== null) {
        $pdo->prepare(
            'UPDATE company_settings SET
                company_name = :company_name,
                tagline = :tagline,
                invoice_header_name = :invoice_header_name,
                barcode_footer_text = :barcode_footer_text,
                show_barcode_footer = :show_barcode_footer,
                show_invoice_logo = :show_invoice_logo,
                show_business_address = :show_business_address,
                show_contact_details = :show_contact_details,
                show_gstin = :show_gstin,
                show_tagline = :show_tagline,
                country = :country,
                updated_by = :updated_by
             WHERE id = :id'
        )->execute([
            'id' => (int) $originalCompany['id'],
            'company_name' => $originalCompany['company_name'],
            'tagline' => $originalCompany['tagline'] ?? null,
            'invoice_header_name' => $originalCompany['invoice_header_name'] ?? null,
            'barcode_footer_text' => $originalCompany['barcode_footer_text'] ?? 'SIMRAN COLLECTION',
            'show_barcode_footer' => $originalCompany['show_barcode_footer'] ?? 1,
            'show_invoice_logo' => $originalCompany['show_invoice_logo'] ?? 1,
            'show_business_address' => $originalCompany['show_business_address'] ?? 1,
            'show_contact_details' => $originalCompany['show_contact_details'] ?? 1,
            'show_gstin' => $originalCompany['show_gstin'] ?? 1,
            'show_tagline' => $originalCompany['show_tagline'] ?? 1,
            'country' => $originalCompany['country'] ?? 'India',
            'updated_by' => $originalCompany['updated_by'] ?? null,
        ]);
    }
    foreach ($createdUserIds as $uid) {
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $uid]);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
