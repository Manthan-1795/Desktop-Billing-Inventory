<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\IdempotencyController;
use App\Controllers\InventoryController;
use App\Controllers\InvoiceController;
use App\Controllers\PaymentController;
use App\Controllers\ReturnController;
use App\Exceptions\ConflictException;
use App\Http\Request;
use App\Services\IdempotencyService;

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

$assert = static function (bool $cond, string $msg): void {
    if (!$cond) {
        throw new RuntimeException($msg);
    }
};

final class IdempTestRollback extends RuntimeException
{
}

try {
    Database::transaction(static function (PDO $pdo) use ($test, $assert): void {
        $idem = new IdempotencyService($pdo);
        $idemCtrl = new IdempotencyController($idem);
        $invCtrl = new InvoiceController();
        $payCtrl = new PaymentController();
        $retCtrl = new ReturnController();
        $adjCtrl = new InventoryController();

        $prodRow = $pdo->query(
            "SELECT p.id AS product_id, pv.id AS variant_id, pv.current_stock
             FROM products p
             INNER JOIN product_variants pv ON pv.product_id = p.id
             WHERE p.is_active = 1 AND pv.is_active = 1 AND pv.current_stock >= 10
             LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$prodRow) {
            throw new RuntimeException('No active product variant with stock >= 10 found for test.');
        }

        $productId = (int) $prodRow['product_id'];
        $variantId = (int) $prodRow['variant_id'];
        $startStock = (float) $prodRow['current_stock'];
        $today = gmdate('Y-m-d');
        $suffix = bin2hex(random_bytes(4));

        $runIdem = static function (Request $req, callable $handler) use ($idem): array {
            ob_start();
            $idem->execute($req, $handler);
            $raw = (string) ob_get_clean();
            return json_decode($raw, true) ?: [];
        };

        // 1. Duplicate invoice creation with same X-Idempotency-Key replays original invoice & deducts stock once
        $test('Duplicate invoice request with same idempotency key returns original invoice without duplicate', function () use ($runIdem, $invCtrl, $pdo, $productId, $variantId, $startStock, $today, $suffix, $assert): void {
            $key = 'inv_test_' . $suffix;
            $body = [
                'customer_id' => null,
                'invoice_date' => $today,
                'supply_type' => 'intra_state',
                'status' => 'finalized',
                'items' => [[
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'quantity' => 2,
                    'unit_price' => '500.00',
                    'discount_percent' => '0.00',
                    'gst_rate' => '12.00',
                ]],
            ];
            $req1 = new Request('POST', '/api/v1/invoices', [], $body, [], ['x-idempotency-key' => $key]);
            $res1 = $runIdem($req1, [$invCtrl, 'store']);
            $req2 = new Request('POST', '/api/v1/invoices', [], $body, [], ['x-idempotency-key' => $key]);
            $res2 = $runIdem($req2, [$invCtrl, 'store']);

            $id1 = (int) ($res1['data']['id'] ?? 0);
            $id2 = (int) ($res2['data']['id'] ?? 0);
            $assert($id1 > 0 && $id1 === $id2, 'Expected same invoice ID on replay');
            $assert(($res1['data']['invoice_number'] ?? '') === ($res2['data']['invoice_number'] ?? ''), 'Expected same invoice number');

            $stockNow = (float) $pdo->query("SELECT current_stock FROM product_variants WHERE id = {$variantId}")->fetchColumn();
            $assert(abs($stockNow - ($startStock - 2.0)) < 0.001, 'Stock must be deducted only once');
        });

        // 2. Identical payload with DIFFERENT idempotency keys creates two legitimate invoices
        $test('Identical invoice payloads with distinct idempotency keys create two separate invoices', function () use ($runIdem, $invCtrl, $productId, $variantId, $today, $suffix, $assert): void {
            $body = [
                'customer_id' => null,
                'invoice_date' => $today,
                'supply_type' => 'intra_state',
                'status' => 'finalized',
                'items' => [[
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'quantity' => 1,
                    'unit_price' => '500.00',
                    'discount_percent' => '0.00',
                    'gst_rate' => '12.00',
                ]],
            ];
            $r1 = $runIdem(new Request('POST', '/api/v1/invoices', [], $body, [], ['x-idempotency-key' => 'inv_a_' . $suffix]), [$invCtrl, 'store']);
            $r2 = $runIdem(new Request('POST', '/api/v1/invoices', [], $body, [], ['x-idempotency-key' => 'inv_b_' . $suffix]), [$invCtrl, 'store']);
            $assert((int) $r1['data']['id'] !== (int) $r2['data']['id'], 'Distinct keys must create separate invoices');
        });

        // 3. Reusing same key with different payload is rejected with 409
        $test('Reusing same idempotency key with different payload throws 409 ConflictException', function () use ($runIdem, $invCtrl, $productId, $variantId, $today, $suffix, $assert): void {
            $key = 'inv_test_' . $suffix;
            $diffBody = [
                'customer_id' => null,
                'invoice_date' => $today,
                'supply_type' => 'intra_state',
                'status' => 'finalized',
                'items' => [[
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'quantity' => 3,
                    'unit_price' => '500.00',
                    'discount_percent' => '0.00',
                    'gst_rate' => '12.00',
                ]],
            ];
            $blocked = false;
            try {
                $runIdem(new Request('POST', '/api/v1/invoices', [], $diffBody, [], ['x-idempotency-key' => $key]), [$invCtrl, 'store']);
            } catch (ConflictException) {
                $blocked = true;
            }
            $assert($blocked, 'Expected ConflictException on mismatched payload');
        });

        // 4. Simultaneous/processing state blocks concurrent duplicate
        $test('In-flight processing key rejects concurrent request with 409', function () use ($idem, $pdo, $suffix, $assert): void {
            $key = 'inflight_' . $suffix;
            $pdo->prepare("INSERT INTO idempotency_keys (idempotency_key, endpoint, request_hash, status, expires_at) VALUES (?, 'POST:/api/v1/payments', ?, 'processing', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY))")
                ->execute([$key, hash('sha256', '[]')]);
            $blocked = false;
            try {
                $idem->execute(new Request('POST', '/api/v1/payments', [], [], [], ['x-idempotency-key' => $key]), static function (): void {});
            } catch (ConflictException $e) {
                $blocked = str_contains($e->getMessage(), 'still processing');
            }
            $assert($blocked, 'Expected still processing ConflictException');
        });

        // 5. Status recovery endpoint returns completed transaction
        $test('Idempotency status recovery returns completed response for interrupted client', function () use ($idemCtrl, $suffix, $assert): void {
            $key = 'inv_test_' . $suffix;
            ob_start();
            $idemCtrl->show(new Request('GET', '/api/v1/idempotency/' . $key, [], [], ['key' => $key]));
            $res = json_decode((string) ob_get_clean(), true);
            $assert(($res['data']['status'] ?? '') === 'completed', 'Expected completed status');
            $assert((int) ($res['data']['response']['data']['id'] ?? 0) > 0, 'Expected recovered invoice data');
        });

        // 6. Payment, Sales Return, and Stock Adjustment idempotency replay
        $test('Payment, Sales Return, and Stock Adjustment replay safely on duplicate key', function () use ($runIdem, $invCtrl, $payCtrl, $retCtrl, $adjCtrl, $productId, $variantId, $today, $suffix, $assert): void {
            $invRes = $runIdem(
                new Request('POST', '/api/v1/invoices', [], [
                    'customer_id' => null,
                    'invoice_date' => $today,
                    'supply_type' => 'intra_state',
                    'status' => 'finalized',
                    'items' => [[
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'quantity' => 2,
                        'unit_price' => '500.00',
                        'discount_percent' => '0.00',
                        'gst_rate' => '12.00',
                    ]],
                ], [], ['x-idempotency-key' => 'inv_for_pay_' . $suffix]),
                [$invCtrl, 'store']
            );
            $invoiceId = (int) $invRes['data']['id'];
            $invoiceItemId = (int) $invRes['data']['items'][0]['id'];

            $payBody = [
                'invoice_id' => $invoiceId,
                'payment_date' => $today,
                'amount' => '200.00',
                'payment_method' => 'cash',
            ];
            $p1 = $runIdem(new Request('POST', '/api/v1/payments', [], $payBody, [], ['x-idempotency-key' => 'pay_' . $suffix]), [$payCtrl, 'storeCustomer']);
            $p2 = $runIdem(new Request('POST', '/api/v1/payments', [], $payBody, [], ['x-idempotency-key' => 'pay_' . $suffix]), [$payCtrl, 'storeCustomer']);
            $assert((int) $p1['data']['id'] === (int) $p2['data']['id'], 'Payment replay must return same payment');

            $retBody = [
                'invoice_id' => $invoiceId,
                'return_date' => $today,
                'refund_method' => 'credit_note',
                'items' => [['invoice_item_id' => $invoiceItemId, 'quantity' => 1, 'restock' => true]],
            ];
            $sr1 = $runIdem(new Request('POST', '/api/v1/sales-returns', [], $retBody, [], ['x-idempotency-key' => 'sret_' . $suffix]), [$retCtrl, 'storeSales']);
            $sr2 = $runIdem(new Request('POST', '/api/v1/sales-returns', [], $retBody, [], ['x-idempotency-key' => 'sret_' . $suffix]), [$retCtrl, 'storeSales']);
            $assert((int) $sr1['data']['id'] === (int) $sr2['data']['id'], 'Sales return replay must return same return');

            $adjBody = [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'direction' => 'increase',
                'quantity' => 2,
                'adjustment_date' => $today,
                'reason_type' => 'audit_correction',
            ];
            $a1 = $runIdem(new Request('POST', '/api/v1/inventory/adjustments', [], $adjBody, [], ['x-idempotency-key' => 'adj_' . $suffix]), [$adjCtrl, 'storeAdjustment']);
            $a2 = $runIdem(new Request('POST', '/api/v1/inventory/adjustments', [], $adjBody, [], ['x-idempotency-key' => 'adj_' . $suffix]), [$adjCtrl, 'storeAdjustment']);
            $assert((string) ($a1['data']['current_stock'] ?? '') === (string) ($a2['data']['current_stock'] ?? ''), 'Stock adjustment replay must return identical stock balance');
        });

        throw new IdempTestRollback();
    });
} catch (IdempTestRollback $ignored) {
    // Expected clean rollback
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
