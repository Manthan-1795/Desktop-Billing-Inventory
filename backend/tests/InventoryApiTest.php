<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\CategoryController;
use App\Controllers\InventoryController;
use App\Controllers\ProductController;
use App\Controllers\UnitController;
use App\Exceptions\ConflictException;
use App\Exceptions\MethodNotAllowedException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Models\CategoryRepository;
use App\Models\ProductRepository;
use App\Models\UnitRepository;
use App\Routes\Router;
use App\Services\DashboardService;
use App\Services\InventoryService;
use App\Services\ProductService;

Env::load(dirname(__DIR__));

final class InvTestRollback extends RuntimeException
{
}

$passed = 0;
$failed = 0;

function assertInv(bool $cond, string $label): void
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
$prodRepo = new ProductRepository();
$prodService = new ProductService();
$invService = new InventoryService();
$dashService = new DashboardService();

// 1. Unit listing (Pieces-only unit system)
$units = $unitRepo->listAll();
assertInv(count($units) === 1 && strtolower((string) ($units[0]['short_name'] ?? '')) === 'pcs', 'Unit listing returns only Pieces (pcs)');

// 2. Category validation & unsupported method check
$catCtrl = new CategoryController($catRepo);
$gotCatValidation = false;
try {
    $catCtrl->store(new Request('POST', '/api/v1/categories', [], ['name' => '']));
} catch (ValidationException $e) {
    $gotCatValidation = $e->getStatusCode() === 422;
}
assertInv($gotCatValidation, 'Category creation rejects empty name with 422');

$router = new Router();
$registerRoutes = require dirname(__DIR__) . '/src/Routes/api.php';
$registerRoutes($router);
$got401 = false;
try {
    $router->dispatch(new Request('DELETE', '/api/v1/products/1'));
} catch (\App\Exceptions\HttpException $e) {
    $got401 = $e->getStatusCode() === 401;
}
assertInv($got401, 'Unauthenticated DELETE /api/v1/products/{id} returns 401');

// 3. Full transactional integration tests (rolled back cleanly at the end)
try {
    Database::transaction(static function (PDO $pdo) use (
        $catRepo,
        $unitRepo,
        $prodService,
        $invService,
        $dashService
    ): void {
        // Category creation & duplicate check
        $catId = $catRepo->create(['name' => 'Test Cat XYZ', 'description' => 'Temp', 'is_active' => true]);
        assertInv($catId > 0, 'Category created successfully');
        assertInv($catRepo->existsByName('test cat xyz'), 'Duplicate category name detected case-insensitively');

        $unitId = (int) $unitRepo->listAll()[0]['id'];

        // Product creation with opening stock
        $created = $prodService->create([
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => 'TEST-SKU-001',
            'barcode' => '8901234567890',
            'name' => 'Test Steel Pipe',
            'description' => 'Test item',
            'hsn_code' => '7304',
            'cost_price' => '100.00',
            'selling_price' => '150.00',
            'gst_rate' => '18.00',
            'tax_type' => 'taxable',
            'min_stock_level' => 10,
            'opening_stock' => 15,
            'is_active' => true,
        ]);
        $prodId = (int) $created['id'];
        assertInv((string) $created['current_stock'] === '15', 'Opening stock initialized on product creation');
        assertInv(
            count($created['recent_movements']) === 1 && $created['recent_movements'][0]['movement_type'] === 'opening',
            'Opening stock recorded in stock_movements ledger'
        );

        // Duplicate SKU & duplicate barcode
        $dupSku = false;
        try {
            $prodService->create([
                'category_id' => $catId,
                'unit_id' => $unitId,
                'sku' => 'test-sku-001',
                'name' => 'Dup SKU',
                'cost_price' => '10.00',
                'selling_price' => '20.00',
            ]);
        } catch (ConflictException $e) {
            $dupSku = $e->getStatusCode() === 409;
        }
        assertInv($dupSku, 'Duplicate SKU rejected with 409 ConflictException');

        $dupBarcode = false;
        try {
            $prodService->create([
                'category_id' => $catId,
                'unit_id' => $unitId,
                'sku' => 'TEST-SKU-002',
                'barcode' => '8901234567890',
                'name' => 'Dup Barcode',
                'cost_price' => '10.00',
                'selling_price' => '20.00',
            ]);
        } catch (ConflictException $e) {
            $dupBarcode = $e->getStatusCode() === 409;
        }
        assertInv($dupBarcode, 'Duplicate barcode rejected with 409 ConflictException');

        // Invalid category reference
        $badRef = false;
        try {
            $prodService->create([
                'category_id' => 9999999,
                'unit_id' => $unitId,
                'sku' => 'TEST-SKU-003',
                'name' => 'Bad Cat',
                'cost_price' => '10.00',
                'selling_price' => '20.00',
            ]);
        } catch (ValidationException $e) {
            $badRef = $e->getStatusCode() === 422;
        }
        assertInv($badRef, 'Invalid category reference rejected with 422');

        // Category delete protection when referenced by products
        assertInv($catRepo->countProducts($catId) === 1, 'Referenced category reports product_count = 1');

        // Dashboard low-stock compatibility (baseline before stock decrease)
        $baseLowStockCount = (int) ($dashService->getDashboardData('7d')['summary']['low_stock_variant_count'] ?? 0);

        // Product editing (must preserve current_stock)
        $updated = $prodService->update($prodId, [
            'category_id' => $catId,
            'unit_id' => $unitId,
            'sku' => 'TEST-SKU-001',
            'name' => 'Test Steel Pipe v2',
            'cost_price' => '110.00',
            'selling_price' => '165.00',
            'min_stock_level' => 10,
        ]);
        assertInv($updated['name'] === 'Test Steel Pipe v2' && (string) $updated['current_stock'] === '15', 'Product edit updates metadata without altering stock');

        // Filtering & pagination
        $paged = $prodService->list(['search' => 'TEST-SKU-001', 'page' => 1, 'per_page' => 10]);
        assertInv(count($paged['items']) === 1 && $paged['pagination']['total'] === 1, 'Product search and pagination work');

        // Stock increase adjustment (+5 => 20)
        $inc = $invService->createAdjustment([
            'product_id' => $prodId,
            'direction' => 'increase',
            'quantity' => 5,
            'adjustment_date' => '2026-12-18',
            'reason_type' => 'audit_correction',
            'notes' => 'Found extra stock',
        ]);
        assertInv((string) $inc['new_stock'] === '20', 'Stock increase adjustment updates balance to 20');

        // Stock decrease adjustment (-12 => 8, now below min_stock_level 10)
        $dec = $invService->createAdjustment([
            'product_id' => $prodId,
            'direction' => 'decrease',
            'quantity' => 12,
            'adjustment_date' => '2026-12-18',
            'reason_type' => 'damage',
            'notes' => 'Damaged units',
        ]);
        assertInv((string) $dec['new_stock'] === '8', 'Stock decrease adjustment updates balance to 8');

        // Negative stock prevention (-10 when stock is 8)
        $negBlocked = false;
        try {
            $invService->createAdjustment([
                'product_id' => $prodId,
                'direction' => 'decrease',
                'quantity' => 10,
                'adjustment_date' => '2026-12-18',
                'reason_type' => 'loss',
            ]);
        } catch (ValidationException $e) {
            $negBlocked = $e->getStatusCode() === 422;
        }
        assertInv($negBlocked, 'Negative stock adjustment prevented with 422 ValidationException');

        // Decimal quantity rejection (1.5 rejected)
        $decRejected = false;
        try {
            $invCtrl = new \App\Controllers\InventoryController($invService);
            $invCtrl->storeAdjustment(new \App\Http\Request('POST', '/api/v1/inventory/adjustments', [], [
                'product_id' => $prodId,
                'direction' => 'increase',
                'quantity' => '1.5',
                'adjustment_date' => '2026-12-18',
                'reason_type' => 'audit_correction',
            ]));
        } catch (ValidationException $e) {
            $decRejected = true;
        }
        assertInv($decRejected, 'Decimal stock adjustment quantity (1.5) rejected with 422 ValidationException');

        // Non-existent product adjustment (404)
        $missingProd = false;
        try {
            $invService->createAdjustment([
                'product_id' => 9999999,
                'direction' => 'increase',
                'quantity' => 1,
                'adjustment_date' => '2026-12-18',
                'reason_type' => 'other',
            ]);
        } catch (NotFoundException $e) {
            $missingProd = $e->getStatusCode() === 404;
        }
        assertInv($missingProd, 'Adjustment on non-existent product throws 404');

        // Stock movement history ledger
        $movements = $invService->listMovements(['product_id' => $prodId, 'page' => 1, 'per_page' => 10]);
        assertInv(count($movements['items']) === 3, 'Stock movement ledger contains opening + 2 adjustments');

        // Dashboard low-stock compatibility
        $dash = $dashService->getDashboardData('7d');
        $foundInTop = false;
        foreach ($dash['low_stock_products'] as $low) {
            if ((int) $low['id'] === $prodId && $low['stock_status'] === 'low_stock') {
                $foundInTop = true;
            }
        }
        $countIncremented = (int) ($dash['summary']['low_stock_variant_count'] ?? 0) === $baseLowStockCount + 1;
        $invLow = $invService->listVariants(['search' => 'TEST-SKU-001', 'stock_status' => 'low_stock', 'page' => 1, 'per_page' => 10]);
        $foundInInventory = count($invLow['items']) >= 1 && (int) ($invLow['items'][0]['product_id'] ?? 0) === $prodId;
        assertInv(($foundInTop || $countIncremented) && $foundInInventory, 'Phase 6 dashboard reflects low-stock product after stock decrease');

        throw new InvTestRollback();
    });
} catch (InvTestRollback $ignored) {
    // Expected rollback
}

$afterCount = (int) Database::connect()->query("SELECT COUNT(*) FROM products WHERE sku = 'TEST-SKU-001'")->fetchColumn();
assertInv($afterCount === 0, 'All test fixtures rolled back cleanly; DB remains clean');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
