<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Models\CategoryRepository;
use App\Models\UnitRepository;
use App\Services\InventoryService;
use App\Services\InvoiceService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReturnService;

Env::load(dirname(__DIR__));
$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_pdel_' . uniqid();
$_ENV['APP_ASSETS_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'assets';
$pdo = Database::connect();

$passed = 0;
$failed = 0;
$test = static function (string $name, callable $fn) use (&$passed, &$failed): void {
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
};

$productService = new ProductService();
$inventoryService = new InventoryService();
$purchaseService = new PurchaseService();
$invoiceService = new InvoiceService();
$returnService = new ReturnService();

$catId = (int) ((new CategoryRepository())->listAll()[0]['id']);
$unitId = (int) ((new UnitRepository())->listAll()[0]['id']);
$supplierId = (int) ($pdo->query('SELECT id FROM suppliers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);
$customerId = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);

$cleanupProducts = [];
$cleanupPurchases = [];
$cleanupInvoices = [];
$cleanupReturns = [];

try {
    // 1. Delete active product without transaction history (with variants, opening stock, and image)
    $test('Deletes active product without transaction history along with variants, opening movements, and image', function () use ($productService, $pdo, $catId, $unitId): void {
        $p = $productService->create([
            'name' => 'Deletable Dress ' . uniqid(),
            'sku' => 'DEL-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => 500,
            'selling_price' => 750,
            'gst_rate' => 12,
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
            'is_active' => 1,
            'variants' => [
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 4, 'min_stock_level' => 2],
                ['size' => '38', 'colour' => 'Pink', 'opening_stock' => 3, 'min_stock_level' => 2],
            ],
        ]);
        $pid = (int) $p['id'];

        $tmpPng = tempnam(sys_get_temp_dir(), 'del_img_') . '.png';
        $pngData = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        file_put_contents($tmpPng, $pngData);
        $withImg = $productService->uploadImage($pid, $tmpPng, strlen($pngData), false);
        @unlink($tmpPng);

        $imgPath = ProductService::getProductImagesDirectory() . DIRECTORY_SEPARATOR . $withImg['image_path'];
        if (!is_file($imgPath)) {
            throw new RuntimeException('Expected uploaded image file to exist before delete');
        }

        $res = $productService->deleteProduct($pid);
        if (!$res['deleted']) {
            throw new RuntimeException('Expected deleted=true');
        }
        if (is_file($imgPath)) {
            throw new RuntimeException('Expected unreferenced product image to be removed after delete');
        }
        $varCount = (int) $pdo->query("SELECT COUNT(*) FROM product_variants WHERE product_id = {$pid}")->fetchColumn();
        $movCount = (int) $pdo->query("SELECT COUNT(*) FROM stock_movements WHERE product_id = {$pid}")->fetchColumn();
        $prodCount = (int) $pdo->query("SELECT COUNT(*) FROM products WHERE id = {$pid}")->fetchColumn();
        if ($varCount !== 0 || $movCount !== 0 || $prodCount !== 0) {
            throw new RuntimeException('Orphaned records remained after product delete');
        }
    });

    // 2. Delete disabled product without transaction history
    $test('Deletes disabled product without transaction history', function () use ($productService, $catId, $unitId): void {
        $p = $productService->create([
            'name' => 'Disabled Deletable ' . uniqid(),
            'sku' => 'DDEL-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => 400,
            'selling_price' => 600,
            'gst_rate' => 12,
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
            'is_active' => 0,
        ]);
        $res = $productService->deleteProduct((int) $p['id']);
        if (!$res['deleted']) {
            throw new RuntimeException('Disabled product without transactions should be deletable');
        }
    });

    // 3. Non-existent product throws NotFoundException
    $test('Deleting non-existent product throws NotFoundException', function () use ($productService): void {
        $threw = false;
        try {
            $productService->deleteProduct(99999999);
        } catch (NotFoundException $e) {
            $threw = true;
        }
        if (!$threw) {
            throw new RuntimeException('Expected NotFoundException');
        }
    });

    // 4. Reject deletion of product referenced by an invoice
    $test('Blocks deletion of product referenced by an invoice', function () use ($productService, $invoiceService, $customerId, $catId, $unitId, &$cleanupProducts, &$cleanupInvoices): void {
        $p = $productService->create([
            'name' => 'Invoiced Dress ' . uniqid(),
            'sku' => 'INVD-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => 500,
            'selling_price' => 800,
            'gst_rate' => 12,
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
            'variants' => [['size' => '36', 'colour' => 'Black', 'opening_stock' => 10, 'min_stock_level' => 2]],
        ]);
        $pid = (int) $p['id'];
        $vid = (int) $p['variants'][0]['id'];
        $cleanupProducts[] = $pid;

        $inv = $invoiceService->create([
            'customer_id' => $customerId,
            'invoice_date' => date('Y-m-d'),
            'supply_type' => 'intra_state',
            'items' => [['product_id' => $pid, 'variant_id' => $vid, 'quantity' => 1, 'unit_price' => 800]],
        ]);
        $cleanupInvoices[] = (int) $inv['id'];

        $blocked = false;
        try {
            $productService->deleteProduct($pid);
        } catch (ConflictException $e) {
            $blocked = str_contains($e->getMessage(), 'invoices');
        }
        if (!$blocked) {
            throw new RuntimeException('Expected ConflictException mentioning invoices');
        }
    });

    // 5. Reject deletion of product referenced by a purchase
    $test('Blocks deletion of product referenced by a purchase', function () use ($productService, $purchaseService, $supplierId, $catId, $unitId, &$cleanupProducts, &$cleanupPurchases): void {
        $p = $productService->create([
            'name' => 'Purchased Dress ' . uniqid(),
            'sku' => 'PURD-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => 500,
            'selling_price' => 800,
            'gst_rate' => 12,
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
            'variants' => [['size' => '38', 'colour' => 'Red', 'opening_stock' => 5, 'min_stock_level' => 2]],
        ]);
        $pid = (int) $p['id'];
        $vid = (int) $p['variants'][0]['id'];
        $cleanupProducts[] = $pid;

        $pur = $purchaseService->create([
            'supplier_id' => $supplierId,
            'purchase_date' => date('Y-m-d'),
            'status' => 'draft',
            'items' => [['product_id' => $pid, 'variant_id' => $vid, 'quantity' => 2, 'unit_cost' => '500.00']],
        ]);
        $cleanupPurchases[] = (int) $pur['id'];

        $blocked = false;
        try {
            $productService->deleteProduct($pid);
        } catch (ConflictException $e) {
            $blocked = str_contains($e->getMessage(), 'purchases');
        }
        if (!$blocked) {
            throw new RuntimeException('Expected ConflictException mentioning purchases');
        }
    });

    // 6. Reject deletion of product referenced by inventory adjustment
    $test('Blocks deletion of product referenced by inventory adjustment', function () use ($productService, $inventoryService, $catId, $unitId, &$cleanupProducts): void {
        $p = $productService->create([
            'name' => 'Adjusted Dress ' . uniqid(),
            'sku' => 'ADJD-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => 500,
            'selling_price' => 800,
            'gst_rate' => 12,
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
            'variants' => [['size' => '40', 'colour' => 'Blue', 'opening_stock' => 5, 'min_stock_level' => 2]],
        ]);
        $pid = (int) $p['id'];
        $vid = (int) $p['variants'][0]['id'];
        $cleanupProducts[] = $pid;

        $inventoryService->createAdjustment([
            'product_id' => $pid,
            'variant_id' => $vid,
            'direction' => 'increase',
            'quantity' => 1,
            'adjustment_date' => date('Y-m-d'),
            'reason_type' => 'audit_correction',
            'notes' => 'Test lock',
        ]);

        $blocked = false;
        try {
            $productService->deleteProduct($pid);
        } catch (ConflictException $e) {
            $blocked = str_contains($e->getMessage(), 'inventory');
        }
        if (!$blocked) {
            throw new RuntimeException('Expected ConflictException mentioning inventory');
        }
    });
} finally {
    foreach ($cleanupInvoices as $iid) {
        $pdo->prepare('DELETE FROM stock_movements WHERE reference_type = "invoice" AND reference_id = :id')->execute(['id' => $iid]);
        $pdo->prepare('DELETE FROM invoices WHERE id = :id')->execute(['id' => $iid]);
    }
    foreach ($cleanupPurchases as $pid) {
        $pdo->prepare('DELETE FROM stock_movements WHERE reference_type = "purchase" AND reference_id = :id')->execute(['id' => $pid]);
        $pdo->prepare('DELETE FROM purchases WHERE id = :id')->execute(['id' => $pid]);
    }
    foreach ($cleanupProducts as $pid) {
        $pdo->prepare('DELETE sa FROM stock_adjustments sa INNER JOIN stock_adjustment_items sai ON sai.stock_adjustment_id = sa.id WHERE sai.product_id = :id')->execute(['id' => $pid]);
        $pdo->prepare('DELETE FROM stock_movements WHERE product_id = :id')->execute(['id' => $pid]);
        $pdo->prepare('DELETE FROM products WHERE id = :id')->execute(['id' => $pid]);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
