<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Models\CategoryRepository;
use App\Models\CustomerRepository;
use App\Models\ProductRepository;
use App\Models\UnitRepository;
use App\Services\InvoiceService;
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
$productRepo = new ProductRepository();
$invoiceService = new InvoiceService();

$catId = (int) ((new CategoryRepository())->listAll()[0]['id']);
$unitId = (int) ((new UnitRepository())->listAll()[0]['id']);
$customerId = (int) ($pdo->query('SELECT id FROM customers WHERE is_active = 1 LIMIT 1')->fetchColumn() ?: 0);

$cleanupProducts = [];
$cleanupInvoices = [];

try {
    // 1. Expanded sizes 32..60 + Price Jumping (Base 600, Jump 40) across multiple colours
    $test('Creates product with sizes 32..60 and Price Jumping (600 + 40/step) across multiple colours', function () use ($productService, $catId, $unitId, &$cleanupProducts): void {
        $allSizes = ['32', '34', '36', '38', '40', '42', '44', '46', '48', '50', '52', '54', '56', '58', '60'];
        $variants = [];
        foreach ($allSizes as $sz) {
            $variants[] = ['size' => $sz, 'colour' => 'Black', 'opening_stock' => 1, 'min_stock_level' => 1];
            $variants[] = ['size' => $sz, 'colour' => 'Red', 'opening_stock' => 1, 'min_stock_level' => 1];
        }

        $p = $productService->create([
            'name' => 'Jump Kurti ' . uniqid(),
            'sku' => 'JMP-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => '450.00',
            'profit_percent' => '7.00',
            'selling_price' => '600.00',
            'is_selling_price_overridden' => true,
            'price_jump_enabled' => true,
            'price_jump_base_price' => '600.00',
            'price_jump_step' => '40.00',
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 1,
            'variants' => $variants,
        ]);
        $pid = (int) $p['id'];
        $cleanupProducts[] = $pid;

        if (!(bool) $p['price_jump_enabled']) {
            throw new RuntimeException('Expected price_jump_enabled=true');
        }
        if (count($p['variants']) !== 30) {
            throw new RuntimeException('Expected 30 variants (15 sizes x 2 colours)');
        }

        $expectedBySize = [
            '32' => '600.00', '34' => '640.00', '36' => '680.00', '38' => '720.00',
            '40' => '760.00', '42' => '800.00', '44' => '840.00', '46' => '880.00',
            '48' => '920.00', '50' => '960.00', '52' => '1000.00', '54' => '1040.00',
            '56' => '1080.00', '58' => '1120.00', '60' => '1160.00',
        ];
        foreach ($p['variants'] as $v) {
            $exp = $expectedBySize[$v['size']] ?? null;
            if ((string) $v['selling_price'] !== $exp) {
                throw new RuntimeException("Size {$v['size']} ({$v['colour']}) expected {$exp}, got {$v['selling_price']}");
            }
            if ($v['cost_price'] !== null && (string) $v['cost_price'] !== '450.00') {
                throw new RuntimeException('Price jumping must not overwrite purchase cost_price');
            }
        }
    });

    // 2. Jump 20, Jump 10, manual override preservation, reset, lowest size change, and disabling
    $test('Supports jump 20/10, preserves manual overrides, handles lowest size change & disable', function () use ($productService, $catId, $unitId, &$cleanupProducts): void {
        $p = $productService->create([
            'name' => 'Jump Override Test ' . uniqid(),
            'sku' => 'JOV-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => '400.00',
            'selling_price' => '600.00',
            'is_selling_price_overridden' => true,
            'price_jump_enabled' => true,
            'price_jump_base_price' => '600.00',
            'price_jump_step' => '20.00',
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 1,
            'variants' => [
                ['size' => '32', 'colour' => 'Black', 'opening_stock' => 2],
                ['size' => '34', 'colour' => 'Black', 'opening_stock' => 2, 'selling_price' => '777.00', 'is_selling_price_overridden' => true],
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 2],
            ],
        ]);
        $pid = (int) $p['id'];
        $cleanupProducts[] = $pid;

        $bySize = [];
        foreach ($p['variants'] as $v) {
            $bySize[$v['size']] = $v['selling_price'];
        }
        if ($bySize['32'] !== '600.00' || $bySize['34'] !== '777.00' || $bySize['36'] !== '640.00') {
            throw new RuntimeException('Jump 20 + manual override mismatch: ' . json_encode($bySize));
        }

        // Change jump to 10 and remove 32 so 34 becomes lowest, while resetting 34 override
        $p2 = $productService->update($pid, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => $p['sku'],
            'name' => $p['name'],
            'cost_price' => '400.00',
            'selling_price' => '600.00',
            'is_selling_price_overridden' => true,
            'price_jump_enabled' => true,
            'price_jump_base_price' => '600.00',
            'price_jump_step' => '10.00',
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 1,
            'variants' => [
                ['size' => '34', 'colour' => 'Black', 'opening_stock' => 2, 'is_selling_price_overridden' => false],
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 2, 'is_selling_price_overridden' => false],
                ['size' => '52', 'colour' => 'Black', 'opening_stock' => 1, 'is_selling_price_overridden' => false],
            ],
        ]);
        $bySize2 = [];
        foreach ($p2['variants'] as $v) {
            $bySize2[$v['size']] = $v['selling_price'];
        }
        if ($bySize2['34'] !== '600.00' || $bySize2['36'] !== '610.00' || $bySize2['52'] !== '690.00') {
            throw new RuntimeException('Lowest-size shift + jump 10 mismatch: ' . json_encode($bySize2));
        }

        // Disable Price Jumping -> non-overridden variants inherit product selling_price (600.00)
        $p3 = $productService->update($pid, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => $p['sku'],
            'name' => $p['name'],
            'cost_price' => '400.00',
            'selling_price' => '600.00',
            'is_selling_price_overridden' => true,
            'price_jump_enabled' => false,
            'gst_rate' => '12.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 1,
            'variants' => [
                ['size' => '34', 'colour' => 'Black', 'opening_stock' => 2, 'is_selling_price_overridden' => false],
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 2, 'is_selling_price_overridden' => false],
                ['size' => '52', 'colour' => 'Black', 'opening_stock' => 1, 'is_selling_price_overridden' => false],
            ],
        ]);
        foreach ($p3['variants'] as $v) {
            if ($v['selling_price'] !== null && (string) $v['selling_price'] !== '600.00') {
                throw new RuntimeException('Expected disabled price jumping to restore common 600.00 (null inheritance)');
            }
        }
        $variantRepo = new \App\Models\ProductVariantRepository();
        foreach ($p3['variants'] as $rv) {
            $resolved = $variantRepo->findById((int) $rv['id']);
            if ((string) ($resolved['selling_price'] ?? '') !== '600.00') {
                throw new RuntimeException('Expected resolved variant selling_price to be 600.00 after disabling price jumping');
            }
        }
    });

    // 3. Billing uses current variant price & historical invoices remain unchanged on later price jump update
    $test('Billing uses Price Jumping variant price and historical invoices remain immutable', function () use ($productService, $invoiceService, $customerId, $catId, $unitId, &$cleanupProducts, &$cleanupInvoices): void {
        $p = $productService->create([
            'name' => 'Billing Jump Dress ' . uniqid(),
            'sku' => 'BJD-' . strtoupper(substr(uniqid(), -6)),
            'category_id' => $catId,
            'unit_id' => $unitId,
            'cost_price' => '400.00',
            'selling_price' => '600.00',
            'is_selling_price_overridden' => true,
            'price_jump_enabled' => true,
            'price_jump_base_price' => '600.00',
            'price_jump_step' => '40.00',
            'gst_rate' => '0.00',
            'tax_type' => 'exempt',
            'min_stock_level' => 1,
            'variants' => [
                ['size' => '32', 'colour' => 'Black', 'opening_stock' => 5],
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 5],
            ],
        ]);
        $pid = (int) $p['id'];
        $cleanupProducts[] = $pid;

        $v36 = null;
        foreach ($p['variants'] as $v) {
            if ($v['size'] === '36') {
                $v36 = $v;
                break;
            }
        }
        if (!$v36 || (string) $v36['selling_price'] !== '680.00') {
            throw new RuntimeException('Expected size 36 (2 size-steps above 32) to be 680.00');
        }

        $inv = $invoiceService->create([
            'customer_id' => $customerId,
            'invoice_date' => date('Y-m-d'),
            'supply_type' => 'intra_state',
            'items' => [['product_id' => $pid, 'variant_id' => (int) $v36['id'], 'quantity' => 1, 'unit_price' => (float) $v36['selling_price']]],
        ]);
        $cleanupInvoices[] = (int) $inv['id'];

        // Update price jump to 100 -> historical invoice must still be 680.00
        $productService->update($pid, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => $p['sku'],
            'name' => $p['name'],
            'cost_price' => '400.00',
            'selling_price' => '600.00',
            'is_selling_price_overridden' => true,
            'price_jump_enabled' => true,
            'price_jump_base_price' => '600.00',
            'price_jump_step' => '100.00',
            'gst_rate' => '0.00',
            'tax_type' => 'exempt',
            'min_stock_level' => 1,
            'variants' => [
                ['size' => '32', 'colour' => 'Black', 'opening_stock' => 5],
                ['size' => '36', 'colour' => 'Black', 'opening_stock' => 5],
            ],
        ]);

        $invReloaded = $invoiceService->getDetail((int) $inv['id']);
        if ((string) $invReloaded['total_amount'] !== '680.00') {
            throw new RuntimeException('Historical invoice total changed after product price jump update!');
        }
    });
} finally {
    foreach ($cleanupInvoices as $iid) {
        $pdo->prepare('DELETE FROM stock_movements WHERE reference_type = "invoice" AND reference_id = :id')->execute(['id' => $iid]);
        $pdo->prepare('DELETE FROM invoices WHERE id = :id')->execute(['id' => $iid]);
    }
    foreach ($cleanupProducts as $pid) {
        $pdo->prepare('DELETE FROM stock_movements WHERE product_id = :id')->execute(['id' => $pid]);
        $pdo->prepare('DELETE FROM products WHERE id = :id')->execute(['id' => $pid]);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
