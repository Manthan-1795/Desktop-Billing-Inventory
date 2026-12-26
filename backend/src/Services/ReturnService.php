<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\InventoryRepository;
use App\Models\InvoiceRepository;
use App\Models\ProductRepository;
use App\Models\ProductVariantRepository;
use App\Models\PurchaseRepository;
use App\Models\ReturnRepository;
use App\Validators\Validator;
use PDO;

final class ReturnService
{
    private ReturnRepository $returns;
    private InvoiceRepository $invoices;
    private PurchaseRepository $purchases;
    private ProductRepository $products;
    private InventoryRepository $inventory;
    private PaymentService $paymentService;
    private ProductVariantRepository $variants;

    public function __construct(
        ?ReturnRepository $returns = null,
        ?InvoiceRepository $invoices = null,
        ?PurchaseRepository $purchases = null,
        ?ProductRepository $products = null,
        ?InventoryRepository $inventory = null,
        ?PaymentService $paymentService = null,
        ?ProductVariantRepository $variants = null
    ) {
        $this->returns = $returns ?? new ReturnRepository();
        $this->invoices = $invoices ?? new InvoiceRepository();
        $this->purchases = $purchases ?? new PurchaseRepository();
        $this->products = $products ?? new ProductRepository();
        $this->inventory = $inventory ?? new InventoryRepository();
        $this->paymentService = $paymentService ?? new PaymentService();
        $this->variants = $variants ?? new ProductVariantRepository();
    }

    public function sources(array $q): array
    {
        $rows = $this->returns->sources($q);
        if (empty($q['document_id']) || !$rows) {
            return $rows;
        }

        // Allocate the original document total (including bill discounts and rounding)
        // across its saved lines. Cumulative rounding keeps partial returns consistent.
        $weights = array_map(fn ($row) => $this->toPaise($row['line_total']), $rows);
        $sum = array_sum($weights);
        $total = $this->toPaise($rows[0]['total_amount']);
        $running = $allocated = 0;
        foreach ($rows as $i => &$row) {
            $running += $weights[$i];
            $next = $sum ? (int) round($total * $running / $sum) : 0;
            $row['credit_paise'] = $next - $allocated;
            $allocated = $next;
        }
        return $rows;
    }

    private function calculateReturn(array $requests): array
    {
        $money = static fn (int $paise): string => number_format($paise / 100, 2, '.', '');
        $totals = array_fill_keys(['taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount', 'total_amount'], 0);
        $items = [];
        foreach ($requests as [$line, $quantity]) {
            $previous = (int) $line['returned_quantity'];
            $count = (int) $line['quantity'];
            $portion = static fn (int $value): int =>
                (int) round($value * ($previous + $quantity) / $count) - (int) round($value * $previous / $count);
            $amount = $portion($line['credit_paise']);
            $item = [
                'unit_price' => $line['unit_price'], 'quantity' => $quantity,
                'gst_rate' => $line['gst_rate'], 'line_total' => $money($amount),
            ];
            $totals['total_amount'] += $amount;
            foreach (['cgst_amount', 'sgst_amount', 'igst_amount'] as $field) {
                $tax = min($amount, $portion($this->toPaise($line[$field])));
                $totals[$field] += $tax;
                $item[$field] = $money($tax);
                $amount -= $tax;
            }
            $totals['taxable_amount'] += $amount;
            $item['taxable_amount'] = $money($amount);
            $items[] = $item;
        }
        return array_map($money, $totals) + ['round_off' => '0.00', 'items' => $items];
    }


    public function listSalesReturns(array $filters): array
    {
        return $this->returns->paginateSalesReturns($filters);
    }

    public function getSalesReturn(int $id): array
    {
        $ret = $this->returns->findSalesReturnById($id);
        if ($ret === null) {
            throw new NotFoundException('Sales return not found.');
        }
        $ret['items'] = $this->returns->getSalesReturnItems($id);
        return $ret;
    }

    public function createSalesReturn(array $data): array
    {
        $invoiceId = (int) $data['invoice_id'];
        $rawItems = $data['items'] ?? [];
        if ($rawItems === []) {
            throw new ValidationException(['items' => ['At least one return item is required.']]);
        }

        $returnId = Database::transaction(function (PDO $pdo) use ($data, $invoiceId, $rawItems): int {
            $invoice = $this->invoices->findByIdForUpdate($invoiceId);
            if ($invoice === null) {
                throw new ValidationException(['invoice_id' => ['Selected invoice does not exist.']]);
            }
            if ($invoice['status'] !== 'finalized') {
                throw new ValidationException(['invoice_id' => ['Sales returns are only allowed for finalized invoices.']]);
            }
            if ((string) $data['return_date'] < (string) $invoice['invoice_date']) {
                throw new ValidationException([
                    'return_date' => ["Sales return date cannot be earlier than the invoice date ({$invoice['invoice_date']})."],
                ]);
            }

            $origItems = array_column($this->sources(['kind' => 'sales', 'document_id' => $invoiceId]), null, 'item_id');

            $calcInputs = [];
            $meta = [];
            $restockByProduct = [];

            foreach ($rawItems as $idx => $raw) {
                $v = Validator::validate((array) $raw, [
                    'invoice_item_id' => 'required|integer|min_value:1',
                    'quantity' => 'required|integer|positive|max_value:1000000',
                    'restock' => 'nullable|boolean',
                ]);

                $itemId = (int) $v['invoice_item_id'];
                if (!isset($origItems[$itemId])) {
                    throw new ValidationException(["items.{$idx}.invoice_item_id" => ['Item does not belong to this invoice.']]);
                }

                $orig = $origItems[$itemId];
                // A repeated source line must not bypass the remaining quantity check.
                unset($origItems[$itemId]);
                $origMilli = $this->toMilli($orig['quantity']);
                $alreadyMilli = $this->toMilli($orig['returned_quantity']);
                $reqMilli = $this->toMilli($v['quantity']);

                if ($reqMilli > ($origMilli - $alreadyMilli)) {
                    throw new ValidationException([
                        "items.{$idx}.quantity" => [
                            sprintf('Return quantity exceeds remaining returnable quantity (%s).', $this->fromMilli($origMilli - $alreadyMilli)),
                        ],
                    ]);
                }

                $calcInputs[] = [$orig, (int) $v['quantity']];

                $restock = array_key_exists('restock', $v) ? (bool) $v['restock'] : true;
                $pid = (int) $orig['product_id'];
                $vid = isset($orig['variant_id']) && (int) $orig['variant_id'] > 0 ? (int) $orig['variant_id'] : 0;
                if ($restock) {
                    $bKey = "{$pid}:{$vid}";
                    if (!isset($restockByProduct[$bKey])) {
                        $restockByProduct[$bKey] = ['product_id' => $pid, 'variant_id' => $vid, 'qty_milli' => 0];
                    }
                    $restockByProduct[$bKey]['qty_milli'] += $reqMilli;
                }

                $meta[] = [
                    'invoice_item_id' => $itemId,
                    'product_id' => $pid,
                    'variant_id' => $vid > 0 ? $vid : null,
                ];
            }

            $calc = $this->calculateReturn($calcInputs);
            $returnNumber = $this->returns->nextReturnNumber('sales');

            $refundAmount = isset($data['refund_amount'])
                ? number_format(min((float) $calc['total_amount'], (float) $data['refund_amount']), 2, '.', '')
                : '0.00';

            $rid = $this->returns->insertSalesReturnHeader([
                'invoice_id' => $invoiceId,
                'customer_id' => $invoice['customer_id'] !== null ? (int) $invoice['customer_id'] : null,
                'return_number' => $returnNumber,
                'return_date' => $data['return_date'],
                'subtotal' => $calc['taxable_amount'],
                'cgst_amount' => $calc['cgst_amount'],
                'sgst_amount' => $calc['sgst_amount'],
                'igst_amount' => $calc['igst_amount'],
                'round_off' => $calc['round_off'],
                'total_amount' => $calc['total_amount'],
                'refund_amount' => $refundAmount,
                'refund_method' => $data['refund_method'] ?? 'credit_note',
                'reason' => $data['reason'] ?? null,
            ]);

            foreach ($calc['items'] as $idx => $ci) {
                $this->returns->insertSalesReturnItem($rid, array_merge($meta[$idx], $ci));
            }

            ksort($restockByProduct);
            foreach ($restockByProduct as $bucket) {
                $pid = $bucket['product_id'];
                $qtyMilli = $bucket['qty_milli'];
                $locked = $this->products->findByIdForUpdate($pid);
                if ($locked === null) {
                    throw new NotFoundException('Product not found.');
                }
                $lockedVariant = $bucket['variant_id'] > 0
                    ? $this->variants->findByIdForUpdate($bucket['variant_id'])
                    : $this->variants->findDefaultForProductForUpdate($pid);
                if ($lockedVariant === null) {
                    throw new NotFoundException('Product variant not found.');
                }
                $resolvedVariantId = (int) $lockedVariant['id'];
                $newMilli = $this->toMilli($lockedVariant['current_stock']) + $qtyMilli;
                $newStock = $this->fromMilli($newMilli);
                $this->variants->updateStock($resolvedVariantId, $newStock);
                $this->variants->syncProductTotalStock($pid);
                $this->inventory->insertMovement([
                    'product_id' => $pid,
                    'variant_id' => $resolvedVariantId,
                    'movement_type' => 'sales_return',
                    'quantity_change' => $this->fromMilli($qtyMilli),
                    'balance_after' => $newStock,
                    'unit_cost' => $locked['cost_price'],
                    'reference_type' => 'sales_return',
                    'reference_id' => $rid,
                    'notes' => "Stock restocked ({$lockedVariant['size']} / {$lockedVariant['colour']}) via sales return {$returnNumber}",
                ]);
            }

            $this->paymentService->recalculateInvoiceBalance($invoiceId, $this->toPaise($invoice['total_amount']));
            return $rid;
        });

        $ret = $this->getSalesReturn($returnId);
        AuditService::log(
            'sales_return.created',
            'sales_return',
            $returnId,
            "Sales return {$ret['return_number']} recorded for invoice #{$ret['invoice_id']} — ₹{$ret['total_amount']}",
            null,
            ['return_number' => $ret['return_number'], 'invoice_id' => $ret['invoice_id'], 'total_amount' => $ret['total_amount']]
        );
        return $ret;
    }

    public function listPurchaseReturns(array $filters): array
    {
        return $this->returns->paginatePurchaseReturns($filters);
    }

    public function getPurchaseReturn(int $id): array
    {
        $ret = $this->returns->findPurchaseReturnById($id);
        if ($ret === null) {
            throw new NotFoundException('Purchase return not found.');
        }
        $ret['items'] = $this->returns->getPurchaseReturnItems($id);
        return $ret;
    }

    public function createPurchaseReturn(array $data): array
    {
        $purchaseId = (int) $data['purchase_id'];
        $rawItems = $data['items'] ?? [];
        if ($rawItems === []) {
            throw new ValidationException(['items' => ['At least one return item is required.']]);
        }

        $returnId = Database::transaction(function (PDO $pdo) use ($data, $purchaseId, $rawItems): int {
            $purchase = $this->purchases->findByIdForUpdate($purchaseId);
            if ($purchase === null) {
                throw new ValidationException(['purchase_id' => ['Selected purchase does not exist.']]);
            }
            if ($purchase['status'] !== 'received') {
                throw new ValidationException(['purchase_id' => ['Purchase returns are only allowed for received purchases.']]);
            }
            if ((string) $data['return_date'] < (string) $purchase['purchase_date']) {
                throw new ValidationException([
                    'return_date' => ["Purchase return date cannot be earlier than the purchase date ({$purchase['purchase_date']})."],
                ]);
            }

            $origItems = array_column($this->sources(['kind' => 'purchase', 'document_id' => $purchaseId]), null, 'item_id');

            $calcInputs = [];
            $meta = [];
            $deductByProduct = [];

            foreach ($rawItems as $idx => $raw) {
                $v = Validator::validate((array) $raw, [
                    'purchase_item_id' => 'required|integer|min_value:1',
                    'quantity' => 'required|integer|positive|max_value:1000000',
                ]);

                $itemId = (int) $v['purchase_item_id'];
                if (!isset($origItems[$itemId])) {
                    throw new ValidationException(["items.{$idx}.purchase_item_id" => ['Item does not belong to this purchase.']]);
                }

                $orig = $origItems[$itemId];
                // A repeated source line must not bypass the remaining quantity check.
                unset($origItems[$itemId]);
                $origMilli = $this->toMilli($orig['quantity']);
                $alreadyMilli = $this->toMilli($orig['returned_quantity']);
                $reqMilli = $this->toMilli($v['quantity']);

                if ($reqMilli > ($origMilli - $alreadyMilli)) {
                    throw new ValidationException([
                        "items.{$idx}.quantity" => [
                            sprintf('Return quantity exceeds remaining returnable quantity (%s).', $this->fromMilli($origMilli - $alreadyMilli)),
                        ],
                    ]);
                }

                $calcInputs[] = [$orig, (int) $v['quantity']];

                $pid = (int) $orig['product_id'];
                $vid = isset($orig['variant_id']) && (int) $orig['variant_id'] > 0 ? (int) $orig['variant_id'] : 0;
                $deductByProduct["{$pid}:{$vid}:{$itemId}"] = [
                    'product_id' => $pid, 'variant_id' => $vid, 'qty_milli' => $reqMilli,
                    'unit_cost' => $orig['unit_price'],
                ];
                $meta[] = [
                    'purchase_item_id' => $itemId,
                    'product_id' => $pid,
                    'variant_id' => $vid > 0 ? $vid : null,
                ];
            }

            $calc = $this->calculateReturn($calcInputs);
            $returnNumber = $this->returns->nextReturnNumber('purchase');

            $rid = $this->returns->insertPurchaseReturnHeader([
                'purchase_id' => $purchaseId,
                'supplier_id' => (int) $purchase['supplier_id'],
                'return_number' => $returnNumber,
                'return_date' => $data['return_date'],
                'subtotal' => $calc['taxable_amount'],
                'cgst_amount' => $calc['cgst_amount'],
                'sgst_amount' => $calc['sgst_amount'],
                'igst_amount' => $calc['igst_amount'],
                'round_off' => $calc['round_off'],
                'total_amount' => $calc['total_amount'],
                'reason' => $data['reason'] ?? null,
            ]);

            foreach ($calc['items'] as $idx => $ci) {
                $this->returns->insertPurchaseReturnItem($rid, array_merge($meta[$idx], $ci));
            }

            ksort($deductByProduct);
            foreach ($deductByProduct as $bucket) {
                $pid = $bucket['product_id'];
                $qtyMilli = $bucket['qty_milli'];
                $locked = $this->products->findByIdForUpdate($pid);
                if ($locked === null) {
                    throw new NotFoundException('Product not found.');
                }
                $lockedVariant = $bucket['variant_id'] > 0
                    ? $this->variants->findByIdForUpdate($bucket['variant_id'])
                    : $this->variants->findDefaultForProductForUpdate($pid);
                if ($lockedVariant === null) {
                    throw new NotFoundException('Product variant not found.');
                }
                $resolvedVariantId = (int) $lockedVariant['id'];
                $newMilli = $this->toMilli($lockedVariant['current_stock']) - $qtyMilli;
                if ($newMilli < 0) {
                    throw new ValidationException([
                        'stock' => [
                            sprintf('Insufficient stock for %s (%s / %s) to process purchase return.', $locked['name'], $lockedVariant['size'], $lockedVariant['colour']),
                        ],
                    ]);
                }
                $newStock = $this->fromMilli($newMilli);
                $this->variants->updateStock($resolvedVariantId, $newStock);
                $this->variants->syncProductTotalStock($pid);
                $this->inventory->insertMovement([
                    'product_id' => $pid,
                    'variant_id' => $resolvedVariantId,
                    'movement_type' => 'purchase_return',
                    'quantity_change' => '-' . $this->fromMilli($qtyMilli),
                    'balance_after' => $newStock,
                    'unit_cost' => $bucket['unit_cost'],
                    'reference_type' => 'purchase_return',
                    'reference_id' => $rid,
                    'notes' => "Stock deducted ({$lockedVariant['size']} / {$lockedVariant['colour']}) via purchase return {$returnNumber}",
                ]);
            }

            $this->paymentService->recalculatePurchaseBalance($purchaseId, $this->toPaise($purchase['total_amount']));
            return $rid;
        });

        return $this->getPurchaseReturn($returnId);
    }

    private function toMilli(string|float|int $val): int
    {
        return (int) round(((float) $val) * 1000);
    }

    private function fromMilli(int $milli): string
    {
        return (string) (int) round(abs($milli) / 1000);
    }

    private function toPaise(string|float|int $val): int
    {
        return (int) round(((float) $val) * 100, 0, PHP_ROUND_HALF_UP);
    }
}
