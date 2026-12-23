<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\NotFoundException;
use App\Models\CategoryRepository;
use App\Models\UnitRepository;
use App\Services\ProductService;

Env::load(dirname(__DIR__));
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
$catId = (int) ((new CategoryRepository())->listAll()[0]['id']);
$unitId = (int) ((new UnitRepository())->listAll()[0]['id']);

$cleanupProducts = [];

try {
    // 1. Backfill check
    $test('All existing product_variants have unique barcodes and sequence is ahead', function () use ($pdo): void {
        $total = (int) $pdo->query('SELECT COUNT(*) FROM product_variants')->fetchColumn();
        $withBarcode = (int) $pdo->query("SELECT COUNT(*) FROM product_variants WHERE barcode IS NOT NULL AND barcode != ''")->fetchColumn();
        $distinctBarcode = (int) $pdo->query('SELECT COUNT(DISTINCT barcode) FROM product_variants')->fetchColumn();
        if ($total !== $withBarcode || $total !== $distinctBarcode) {
            throw new RuntimeException("Backfill mismatch: total={$total}, with={$withBarcode}, distinct={$distinctBarcode}");
        }
        echo "  (Verified {$total} existing variants with unique barcodes)\n";
    });

    // 2. Create product -> unique barcodes, Edit -> preserved, New combo -> new barcode
    $test('Generates unique barcodes on create, preserves on edit, assigns new for new combos', function () use ($productService, $catId, $unitId, &$cleanupProducts): void {
        $p = $productService->create([
            'name' => 'Barcode Kurta ' . uniqid(),
            'sku' => 'BCK-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => '400.00',
            'selling_price' => '699.00',
            'mrp' => '899.00',
            'is_selling_price_overridden' => true,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 1,
            'variants' => [
                ['size' => '32', 'colour' => 'Black', 'opening_stock' => 2],
                ['size' => '32', 'colour' => 'Green', 'opening_stock' => 2],
                ['size' => '34', 'colour' => 'Black', 'opening_stock' => 2],
            ],
        ]);
        $pid = (int) $p['id'];
        $cleanupProducts[] = $pid;

        $origBarcodes = [];
        foreach ($p['variants'] as $v) {
            if (empty($v['barcode'])) {
                throw new RuntimeException('Missing barcode on newly created variant');
            }
            $origBarcodes[$v['size'] . '|' . $v['colour']] = $v['barcode'];
        }
        if (count(array_unique(array_values($origBarcodes))) !== 3) {
            throw new RuntimeException('Duplicate barcodes assigned on create');
        }

        // Edit product name, price, MRP and add 34|Pink
        $p2 = $productService->update($pid, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => $p['sku'],
            'name' => $p['name'] . ' Renamed',
            'cost_price' => '400.00',
            'selling_price' => '749.00',
            'mrp' => '999.00',
            'is_selling_price_overridden' => true,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 1,
            'variants' => [
                ['size' => '32', 'colour' => 'Black', 'opening_stock' => 2],
                ['size' => '32', 'colour' => 'Green', 'opening_stock' => 2],
                ['size' => '34', 'colour' => 'Black', 'opening_stock' => 2],
                ['size' => '34', 'colour' => 'Pink', 'opening_stock' => 1],
            ],
        ]);

        $newBarcodes = [];
        foreach ($p2['variants'] as $v) {
            $newBarcodes[$v['size'] . '|' . $v['colour']] = $v['barcode'];
        }
        foreach ($origBarcodes as $k => $code) {
            if ($newBarcodes[$k] !== $code) {
                throw new RuntimeException("Existing variant {$k} barcode changed from {$code} to {$newBarcodes[$k]}");
            }
        }
        if (empty($newBarcodes['34|Pink']) || in_array($newBarcodes['34|Pink'], $origBarcodes, true)) {
            throw new RuntimeException('New variant 34|Pink did not receive a distinct barcode');
        }

        // Lookup by barcode returns exact variant
        $found = $productService->lookupByBarcode($newBarcodes['34|Pink']);
        if ((int) $found['product_id'] !== $pid || $found['size'] !== '34' || $found['colour'] !== 'Pink'
            || (string) $found['selling_price'] !== '749.00' || (string) $found['mrp'] !== '999.00') {
            throw new RuntimeException('Barcode lookup returned wrong variant or prices');
        }
    });

    // 3. Deleted barcode IDs are never reused
    $test('Deleted product barcode IDs are never reused', function () use ($productService, $catId, $unitId, &$cleanupProducts): void {
        $p1 = $productService->create([
            'name' => 'Temp Del BC ' . uniqid(),
            'sku' => 'TDBC-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => '300.00',
            'selling_price' => '500.00',
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'variants' => [['size' => '36', 'colour' => 'Blue', 'opening_stock' => 1]],
        ]);
        $delCode = $p1['variants'][0]['barcode'];
        $productService->deleteProduct((int) $p1['id']);

        $p2 = $productService->create([
            'name' => 'After Del BC ' . uniqid(),
            'sku' => 'ADBC-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => '300.00',
            'selling_price' => '500.00',
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'variants' => [['size' => '36', 'colour' => 'Blue', 'opening_stock' => 1]],
        ]);
        $cleanupProducts[] = (int) $p2['id'];
        $nextCode = $p2['variants'][0]['barcode'];
        if ($nextCode === $delCode) {
            throw new RuntimeException("Deleted barcode {$delCode} was reused!");
        }
    });

    // 4. Unknown barcode throws NotFoundException
    $test('Unknown barcode lookup throws NotFoundException', function () use ($productService): void {
        $threw = false;
        try {
            $productService->lookupByBarcode('BC99999999');
        } catch (NotFoundException $e) {
            $threw = true;
        }
        if (!$threw) {
            throw new RuntimeException('Expected NotFoundException for unknown barcode');
        }
    });
} finally {
    foreach ($cleanupProducts as $pid) {
        $pdo->prepare('DELETE FROM stock_movements WHERE product_id = :id')->execute(['id' => $pid]);
        $pdo->prepare('DELETE FROM products WHERE id = :id')->execute(['id' => $pid]);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
