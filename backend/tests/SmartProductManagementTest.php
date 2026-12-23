<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\UnauthorizedException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Middleware\AuthMiddleware;
use App\Models\CategoryRepository;
use App\Models\UnitRepository;
use App\Services\BackupService;
use App\Services\ProductService;

Env::load(dirname(__DIR__));
$testAssetsDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_smart_prod_assets_' . getmypid();
$testBackupDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_smart_prod_backups_' . getmypid();
$testConfigDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_smart_prod_config_' . getmypid();
putenv('APP_ASSETS_DIR=' . $testAssetsDir);
$_ENV['APP_ASSETS_DIR'] = $testAssetsDir;
putenv('APP_BACKUP_DIR=' . $testBackupDir);
$_ENV['APP_BACKUP_DIR'] = $testBackupDir;
putenv('APP_CONFIG_DIR=' . $testConfigDir);
$_ENV['APP_CONFIG_DIR'] = $testConfigDir;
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

$assertEq = static function (mixed $expected, mixed $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        throw new RuntimeException(($msg !== '' ? $msg . ' — ' : '') . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};

$service = new ProductService();
$cats = (new CategoryRepository())->listAll();
$units = (new UnitRepository())->listAll();
$catId = (int) $cats[0]['id'];
$unitId = (int) $units[0]['id'];
$suffix = strtoupper(bin2hex(random_bytes(3)));
$createdIds = [];
$backupCreated = null;

try {
    $prodId = null;

    // 1. Create product with ₹700 and 7% -> ₹749.00
    $test('Create product with purchase ₹700 and 7% markup calculates ₹749.00', function () use ($service, $catId, $unitId, $suffix, &$prodId, &$createdIds, $assertEq): void {
        $created = $service->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "P17-{$suffix}",
            'name' => "Phase 17 Kurti {$suffix}",
            'cost_price' => '700.00',
            'profit_percent' => '7.00',
            'selling_price' => '0.00',
            'is_selling_price_overridden' => false,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
            'variants' => [
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 4],
                ['size' => '38', 'colour' => 'Pink', 'opening_stock' => 6],
            ],
        ], 'test_runner');
        $prodId = (int) $created['id'];
        $createdIds[] = $prodId;
        $assertEq('749.00', (string) $created['selling_price']);
        $assertEq('7.00', (string) $created['profit_percent']);
        $assertEq(10, (int) $created['current_stock'], 'Total stock equals sum of variants');
    });

    // 2. Change markup to 10% -> ₹770.00
    $test('Change markup to 10% recalculates selling price to ₹770.00', function () use ($service, &$prodId, $catId, $unitId, $suffix, $assertEq): void {
        $updated = $service->update($prodId, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "P17-{$suffix}",
            'name' => "Phase 17 Kurti {$suffix}",
            'cost_price' => '700.00',
            'profit_percent' => '10.00',
            'selling_price' => '749.00',
            'is_selling_price_overridden' => false,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
        ], 'test_runner');
        $assertEq('770.00', (string) $updated['selling_price']);
    });

    // 3. Change purchase price to ₹800 at 10% -> ₹880.00
    $test('Change purchase price to ₹800 recalculates selling price to ₹880.00', function () use ($service, &$prodId, $catId, $unitId, $suffix, $assertEq): void {
        $updated = $service->update($prodId, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "P17-{$suffix}",
            'name' => "Phase 17 Kurti {$suffix}",
            'cost_price' => '800.00',
            'profit_percent' => '10.00',
            'selling_price' => '770.00',
            'is_selling_price_overridden' => false,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
        ], 'test_runner');
        $assertEq('880.00', (string) $updated['selling_price']);
    });

    // 4. Manual override preserved on purchase price change
    $test('Manual selling price override ₹925.00 is preserved when purchase price changes', function () use ($service, &$prodId, $catId, $unitId, $suffix, $assertEq): void {
        $service->update($prodId, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "P17-{$suffix}",
            'name' => "Phase 17 Kurti {$suffix}",
            'cost_price' => '800.00',
            'profit_percent' => '10.00',
            'selling_price' => '925.00',
            'is_selling_price_overridden' => true,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
        ], 'test_runner');

        $updated2 = $service->update($prodId, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "P17-{$suffix}",
            'name' => "Phase 17 Kurti {$suffix}",
            'cost_price' => '850.00',
            'profit_percent' => '10.00',
            'selling_price' => '925.00',
            'is_selling_price_overridden' => true,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
        ], 'test_runner');
        $assertEq('925.00', (string) $updated2['selling_price']);
        $assertEq(1, (int) $updated2['is_selling_price_overridden']);
    });

    // 5. Restore automatic pricing -> ₹850 + 10% = ₹935.00
    $test('Restoring automatic pricing recalculates ₹850 + 10% = ₹935.00', function () use ($service, &$prodId, $catId, $unitId, $suffix, $assertEq): void {
        $updated = $service->update($prodId, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "P17-{$suffix}",
            'name' => "Phase 17 Kurti {$suffix}",
            'cost_price' => '850.00',
            'profit_percent' => '10.00',
            'selling_price' => '925.00',
            'is_selling_price_overridden' => false,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
        ], 'test_runner');
        $assertEq('935.00', (string) $updated['selling_price']);
        $assertEq(0, (int) $updated['is_selling_price_overridden']);
    });

    // 6. Variant-level smart pricing & price history
    $test('Variant-level markup pricing & price history recorded accurately', function () use ($service, &$prodId, $catId, $unitId, $suffix, $assertEq): void {
        $updated = $service->update($prodId, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => "P17-{$suffix}",
            'name' => "Phase 17 Kurti {$suffix}",
            'cost_price' => '850.00',
            'profit_percent' => '10.00',
            'selling_price' => '935.00',
            'is_selling_price_overridden' => false,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 2,
            'variants' => [
                ['size' => '36', 'colour' => 'Black', 'cost_price' => '900.00', 'profit_percent' => '10.00', 'is_selling_price_overridden' => false],
                ['size' => '38', 'colour' => 'Pink', 'cost_price' => '950.00', 'profit_percent' => '15.00', 'is_selling_price_overridden' => false],
            ],
        ], 'test_runner');
        $vars = $updated['variants'];
        $assertEq('990.00', (string) $vars[0]['selling_price']);
        $assertEq('1092.50', (string) $vars[1]['selling_price']);
        if (count($updated['price_history'] ?? []) < 5) {
            throw new RuntimeException('Expected price history entries to be recorded.');
        }
    });

    // 7. Auto SKU & Duplicate product
    $test('Auto SKU generation and Duplicate Product (zero opening stock by default)', function () use ($service, &$prodId, &$createdIds, $assertEq): void {
        $skuRes = $service->generateNextSku('CL');
        if (empty($skuRes['sku'])) {
            throw new RuntimeException('Expected generated SKU');
        }
        $dup = $service->duplicate($prodId, [
            'name' => 'Phase 17 Duplicate',
            'sku' => $skuRes['sku'],
            'copy_variants' => true,
            'copy_opening_stock' => false,
        ], 'test_runner');
        $createdIds[] = (int) $dup['id'];
        $assertEq(0, (int) $dup['current_stock'], 'Duplicate does not copy stock unless requested');
        $assertEq(2, count($dup['variants'] ?? []));
    });

    // 8. Document upload, invalid type rejection, rename, replace, download, delete, backup/restore
    $test('Document upload, validation, rename, replace, download, backup/restore, and delete', function () use ($service, &$prodId, &$backupCreated, $assertEq): void {
        $tmpBad = tempnam(sys_get_temp_dir(), 'p17bad');
        file_put_contents($tmpBad, "MZ\x90\x00not a pdf");
        $rejected = false;
        try {
            $service->uploadDocument($prodId, $tmpBad, 'malware.pdf', filesize($tmpBad), 'Other', 'Bad File', false);
        } catch (ValidationException) {
            $rejected = true;
        }
        @unlink($tmpBad);
        if (!$rejected) {
            throw new RuntimeException('Fake PDF should be rejected');
        }

        $tmpPdf = tempnam(sys_get_temp_dir(), 'p17pdf');
        file_put_contents($tmpPdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $doc = $service->uploadDocument($prodId, $tmpPdf, 'catalogue.pdf', filesize($tmpPdf), 'Product Catalogue', 'Summer Catalogue', false);
        @unlink($tmpPdf);
        $docId = (int) $doc['id'];
        $assertEq('Summer Catalogue', $doc['display_name']);

        $renamed = $service->updateDocumentMeta($prodId, $docId, 'Kurti Catalogue 2026', 'Fabric Details');
        $assertEq('Kurti Catalogue 2026', $renamed['display_name']);
        $assertEq('Fabric Details', $renamed['category']);

        $tmpPng = tempnam(sys_get_temp_dir(), 'p17png');
        $img = imagecreatetruecolor(10, 10);
        imagepng($img, $tmpPng);
        imagedestroy($img);
        $replaced = $service->replaceDocument($prodId, $docId, $tmpPng, 'fabric.png', filesize($tmpPng), false);
        @unlink($tmpPng);
        $assertEq('fabric.png', $replaced['original_filename']);

        $resolved = $service->resolveDocumentFilePath($prodId, $docId);
        if (!is_file($resolved['path'])) {
            throw new RuntimeException('Stored document missing on disk');
        }

        // Backup & restore document file
        $backupService = new BackupService();
        $backupCreated = $backupService->createBackup('manual');
        @unlink($resolved['path']);
        $backupService->restoreBackup($backupCreated['filename']);
        if (!is_file($resolved['path'])) {
            throw new RuntimeException('Document file was not restored from backup');
        }

        $service->deleteDocument($prodId, $docId);
        $assertEq([], $service->listDocuments($prodId));
    });

    // 9. Unauthorized request blocked
    $test('Unauthorized request without session token is rejected with 401', function (): void {
        $req = new Request('GET', '/api/v1/products/next-sku', [], [], []);
        $blocked = false;
        try {
            AuthMiddleware::requireAuth($req);
        } catch (UnauthorizedException) {
            $blocked = true;
        }
        if (!$blocked) {
            throw new RuntimeException('Expected UnauthorizedException');
        }
    });
} finally {
    foreach ($createdIds as $cid) {
        $pdo->prepare('DELETE FROM stock_movements WHERE product_id = :id')->execute(['id' => $cid]);
        $pdo->prepare('DELETE FROM products WHERE id = :id')->execute(['id' => $cid]);
    }
    if ($backupCreated !== null) {
        try {
            (new BackupService())->deleteBackup($backupCreated['filename']);
        } catch (Throwable) {
        }
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
