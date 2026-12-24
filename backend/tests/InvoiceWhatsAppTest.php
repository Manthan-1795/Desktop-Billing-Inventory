<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\InvoiceController;
use App\Exceptions\ConflictException;
use App\Http\Request;
use App\Models\CategoryRepository;
use App\Models\CustomerRepository;
use App\Models\SettingsRepository;
use App\Models\UnitRepository;
use App\Services\InvoiceService;
use App\Services\InvoiceShareService;
use App\Services\ProductService;

Env::load(dirname(__DIR__));
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_share_' . bin2hex(random_bytes(6));
mkdir($root);
$_ENV['APP_PDF_DIR'] = $root;
$_ENV['APP_CONFIG_DIR'] = $root;
$passed = 0;
final class ShareTestRollback extends RuntimeException {}

function checkShare(bool $ok, string $label): void
{
    global $passed;
    if (!$ok) throw new RuntimeException('[FAIL] ' . $label);
    echo "[PASS] $label\n";
    $passed++;
}

function shareResponse(callable $handler, Request $req): array
{
    ob_start();
    try {
        $handler($req);
        return json_decode(ob_get_contents(), true, 512, JSON_THROW_ON_ERROR)['data'];
    } finally {
        ob_end_clean();
    }
}

try {
    Database::transaction(static function (PDO $pdo) use ($root): void {
        $customer = (new CustomerRepository())->create([
            'name' => 'QA Buyer', 'phone' => '9876500099', 'email' => null, 'gstin' => null,
            'state_name' => 'Maharashtra', 'state_code' => '27', 'billing_address' => null,
            'shipping_address' => null, 'is_active' => true, 'notes' => null,
        ]);
        $item = (new ProductService())->create([
            'category_id' => (int) (new CategoryRepository())->listAll()[0]['id'],
            'unit_id' => (int) (new UnitRepository())->listAll()[0]['id'],
            'sku' => 'QA-SHARE-' . bin2hex(random_bytes(4)), 'name' => 'Test shirt',
            'cost_price' => '100.00', 'selling_price' => '200.00', 'gst_rate' => '5.00',
            'tax_type' => 'taxable', 'opening_stock' => 15,
        ]);
        $ctrl = new InvoiceController();
        $service = new InvoiceShareService();
        $body = [
            'customer_id' => $customer, 'invoice_date' => date('Y-m-d'), 'status' => 'draft',
            'items' => [['product_id' => $item['id'], 'quantity' => 1, 'unit_price' => '200.00']],
        ];
        $draft = shareResponse([$ctrl, 'store'], new Request('POST', '/api/v1/invoices', [], $body));
        $id = (int) $draft['id'];
        try {
            $service->prepare($id);
            checkShare(false, 'Draft was shared');
        } catch (ConflictException) {
            checkShare(!glob($root . '/*.pdf'), 'Draft cannot be shared or automatically exported');
        }
        try {
            $service->copyPdf($id);
            checkShare(false, 'Draft copied');
        } catch (ConflictException) {
            checkShare(!glob($root . '/*.pdf'), 'Draft cannot be copied');
        }
        $invoice = shareResponse([$ctrl, 'finalize'], new Request('PATCH', '/', [], [], ['id' => $id]));
        checkShare($invoice['pdf_saved'] && count(glob($root . '/*.pdf')) === 1, 'Finalizing automatically saves an offline PDF');
        $prepared = $service->prepare($id);
        checkShare(!$service->copyPdf($id), 'CLI test runs cannot change the local clipboard');
        checkShare($prepared['invoice']['customer_phone'] === '9876500099'
            && $prepared['invoice']['customer_name_snapshot'] === 'QA Buyer', 'Saved name and phone prefilled');
        checkShare(str_starts_with(file_get_contents($root . '/' . $prepared['filename']), '%PDF-')
            && !array_key_exists('history', $prepared), 'Preparing a PDF returns no sharing history');
        $baseline = (new InvoiceService())->getDetail($id);
        $count = $pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn();
        $stock = $pdo->query('SELECT SUM(current_stock) FROM products')->fetchColumn();
        // Existing installations can have old sharing records. They must stay untouched.
        $pdo->prepare("INSERT INTO invoice_whatsapp_shares (invoice_id, phone, status) VALUES (?, ?, 'pending')")
            ->execute([$id, '919876500011']);
        $records = $pdo->prepare('SELECT * FROM invoice_whatsapp_shares WHERE invoice_id = ? ORDER BY id');
        $records->execute([$id]);
        $before = $records->fetchAll(PDO::FETCH_ASSOC);
        $again = $service->prepare($id);
        checkShare(!array_key_exists('history', $again) && !array_key_exists('whatsapp_status', $again['invoice']),
            'Existing statuses are not shown');
        checkShare($again['invoice']['customer_phone'] === '9876500099', 'Old recipients cannot override the customer phone');
        checkShare($again['filename'] === $prepared['filename'], 'Sharing reuses the saved invoice PDF filename');
        $records->execute([$id]);
        checkShare($records->fetchAll(PDO::FETCH_ASSOC) === $before, 'Sharing neither records nor changes a status');
        checkShare($baseline === (new InvoiceService())->getDetail($id)
            && $count === $pdo->query('SELECT COUNT(*) FROM invoices')->fetchColumn()
            && $stock === $pdo->query('SELECT SUM(current_stock) FROM products')->fetchColumn(),
            'Sharing leaves customer phone, sale, payments, tax, stock and invoice count unchanged');
        $body['customer_id'] = null;
        $body['status'] = 'finalized';
        $walkIn = shareResponse([$ctrl, 'store'], new Request('POST', '/', [], $body));
        checkShare($walkIn['pdf_saved'] && $service->prepare((int) $walkIn['id'])['invoice']['customer_phone'] === null,
            'Walk-in sale saves a PDF and allows manual number entry');
        checkShare(!array_key_exists('history', $service->prepare((int) $walkIn['id'])), 'Walk-in bills have no sharing history');
        (new SettingsRepository())->saveApplicationPreferences(['whatsapp_enabled' => false]);
        try {
            $service->prepare($id);
            checkShare(false, 'Disabled sharing bypassed');
        } catch (ConflictException) {
            checkShare(true, 'Disabled sharing is enforced on the server');
        }
        $_ENV['APP_PDF_DIR'] = $root . '/app_preferences.json';
        $saved = shareResponse([$ctrl, 'store'], new Request('POST', '/', [], $body));
        checkShare($saved['status'] === 'finalized' && !$saved['pdf_saved'], 'PDF failure never rolls back or duplicates a sale');
        throw new ShareTestRollback();
    });
} catch (ShareTestRollback) {
    echo "Summary: $passed passed, 0 failed.\n";
} finally {
    foreach (glob($root . '/*') as $file) @unlink($file);
    @rmdir($root);
}
