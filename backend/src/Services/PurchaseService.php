<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\InventoryRepository;
use App\Models\ProductRepository;
use App\Models\ProductVariantRepository;
use App\Models\PurchaseRepository;
use App\Models\SupplierRepository;
use App\Validators\Validator;
use PDO;

final class PurchaseService
{
    private PurchaseRepository $purchases;
    private SupplierRepository $suppliers;
    private ProductRepository $products;
    private InventoryRepository $inventory;
    private ProductVariantRepository $variants;

    public function __construct(
        ?PurchaseRepository $purchases = null,
        ?SupplierRepository $suppliers = null,
        ?ProductRepository $products = null,
        ?InventoryRepository $inventory = null,
        ?ProductVariantRepository $variants = null
    ) {
        $this->purchases = $purchases ?? new PurchaseRepository();
        $this->suppliers = $suppliers ?? new SupplierRepository();
        $this->products = $products ?? new ProductRepository();
        $this->inventory = $inventory ?? new InventoryRepository();
        $this->variants = $variants ?? new ProductVariantRepository();
    }

    public function list(array $filters): array
    {
        return $this->purchases->paginate($filters);
    }

    public function getDetail(int $id): array
    {
        $purchase = $this->purchases->findById($id);
        if ($purchase === null) {
            throw new NotFoundException('Purchase not found.');
        }

        $purchase['items'] = $this->purchases->getItems($id);
        $purchase['stock_movements'] = $this->purchases->getMovements($id);

        return $purchase;
    }

    private function checkSupplierBill(array $data, int $exceptId = 0): ?string
    {
        $supplierId = (int) $data['supplier_id'];
        $supplier = $this->purchases->lockSupplier($supplierId);
        if (!$supplier || !$supplier['is_active']) {
            throw new ValidationException(['supplier_id' => ['Choose an active supplier.']]);
        }
        $number = trim((string) ($data['supplier_invoice_number'] ?? ''));
        if ($number === '') {
            return null;
        }
        $existing = $this->purchases->findBillReference($supplierId, $number, $exceptId);
        if ($existing) {
            throw new ConflictException("This supplier invoice already exists on purchase {$existing['purchase_number']}.");
        }
        return $number;
    }

    private function recordPayment(int $purchaseId, array $payment): void
    {
        $valid = Validator::validate($payment, [
            'amount' => 'required|decimal:2|positive|max_value:99999999.99',
            'payment_method' => 'required|in:cash,upi,card,bank_transfer,cheque,other',
            'payment_date' => 'required|date|not_future',
            'reference_number' => 'nullable|string|max:100',
        ]);
        (new PaymentService())->recordSupplierPayment(['purchase_id' => $purchaseId] + $valid);
    }

    public function create(array $data): array
    {
        $supplier = $this->suppliers->findById((int) $data['supplier_id']);
        if ($supplier === null) {
            throw new ValidationException(['supplier_id' => ['Selected supplier does not exist.']]);
        }
        if (!empty($data['due_date']) && (string) $data['due_date'] < (string) $data['purchase_date']) {
            throw new ValidationException(['due_date' => ['Due date cannot be earlier than purchase date.']]);
        }

        $status = $data['status'] ?? 'received';
        if ($status === 'draft' && isset($data['payment'])) {
            throw new ValidationException(['payment' => ['Receive the goods before recording a payment.']]);
        }
        $supplyType = $this->resolveSupplyType($data['supply_type'] ?? null, $supplier['state_code'] ?? null);
        $isTaxInclusive = (bool) ($data['is_tax_inclusive'] ?? false);
        $autoRoundOff = (bool) ($data['auto_round_off'] ?? false);

        [$preparedItems, $calc] = $this->prepareAndCalculateItems(
            $data['items'],
            $supplyType,
            $isTaxInclusive,
            $autoRoundOff
        );

        $purchaseId = Database::transaction(function (PDO $pdo) use (
            $data,
            $supplier,
            $status,
            $supplyType,
            $isTaxInclusive,
            $preparedItems,
            $calc
        ): int {
            $reference = $this->checkSupplierBill($data);
            $purchaseNumber = $this->purchases->nextPurchaseNumber();
            $id = $this->purchases->insertHeader([
                'supplier_id' => (int) $supplier['id'],
                'purchase_number' => $purchaseNumber,
                'supplier_invoice_number' => $reference,
                'purchase_date' => $data['purchase_date'],
                'due_date' => $data['due_date'] ?? null,
                'supply_type' => $supplyType,
                'is_tax_inclusive' => $isTaxInclusive,
                'subtotal' => $calc['subtotal'],
                'discount_amount' => $calc['discount_amount'],
                'taxable_amount' => $calc['taxable_amount'],
                'cgst_amount' => $calc['cgst_amount'],
                'sgst_amount' => $calc['sgst_amount'],
                'igst_amount' => $calc['igst_amount'],
                'round_off' => $calc['round_off'],
                'total_amount' => $calc['total_amount'],
                'status' => $status,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($preparedItems as $item) {
                $this->purchases->insertItem($id, $item);
            }

            if ($status === 'received') {
                $this->applyStockReceipt($id, $purchaseNumber, $preparedItems);
                if (isset($data['payment'])) {
                    $this->recordPayment($id, $data['payment']);
                }
            }

            return $id;
        });

        return $this->getDetail($purchaseId);
    }

    public function updateDraft(int $id, array $data): array
    {
        if (isset($data['payment'])) {
            throw new ValidationException(['payment' => ['Receive the goods before recording a payment.']]);
        }
        $supplier = $this->suppliers->findById((int) $data['supplier_id']);
        if ($supplier === null) {
            throw new ValidationException(['supplier_id' => ['Selected supplier does not exist.']]);
        }
        if (!empty($data['due_date']) && (string) $data['due_date'] < (string) $data['purchase_date']) {
            throw new ValidationException(['due_date' => ['Due date cannot be earlier than purchase date.']]);
        }

        $supplyType = $this->resolveSupplyType($data['supply_type'] ?? null, $supplier['state_code'] ?? null);
        $isTaxInclusive = (bool) ($data['is_tax_inclusive'] ?? false);
        $autoRoundOff = (bool) ($data['auto_round_off'] ?? false);

        [$preparedItems, $calc] = $this->prepareAndCalculateItems(
            $data['items'],
            $supplyType,
            $isTaxInclusive,
            $autoRoundOff
        );

        Database::transaction(function (PDO $pdo) use (
            $id,
            $supplier,
            $data,
            $supplyType,
            $isTaxInclusive,
            $preparedItems,
            $calc
        ): void {
            $reference = $this->checkSupplierBill($data, $id);
            $existing = $this->purchases->findByIdForUpdate($id);
            if ($existing === null) {
                throw new NotFoundException('Purchase not found.');
            }
            if ($existing['status'] !== 'draft') {
                throw new ConflictException('Only draft purchases can be edited.');
            }

            $this->purchases->updateHeader($id, [
                'supplier_id' => (int) $supplier['id'],
                'supplier_invoice_number' => $reference,
                'purchase_date' => $data['purchase_date'],
                'due_date' => $data['due_date'] ?? null,
                'supply_type' => $supplyType,
                'is_tax_inclusive' => $isTaxInclusive,
                'subtotal' => $calc['subtotal'],
                'discount_amount' => $calc['discount_amount'],
                'taxable_amount' => $calc['taxable_amount'],
                'cgst_amount' => $calc['cgst_amount'],
                'sgst_amount' => $calc['sgst_amount'],
                'igst_amount' => $calc['igst_amount'],
                'round_off' => $calc['round_off'],
                'total_amount' => $calc['total_amount'],
                'notes' => $data['notes'] ?? null,
            ]);

            $this->purchases->deleteItems($id);
            foreach ($preparedItems as $item) {
                $this->purchases->insertItem($id, $item);
            }
        });

        return $this->getDetail($id);
    }

    public function receiveDraft(int $id, array $changes = []): array
    {
        Database::transaction(function (PDO $pdo) use ($id, $changes): void {
            $payment = $changes['payment'] ?? null;
            unset($changes['payment']);
            if ($changes !== []) {
                $this->updateDraft($id, $changes);
            }
            $existing = $this->purchases->findByIdForUpdate($id);
            if ($existing === null) {
                throw new NotFoundException('Purchase not found.');
            }
            if ($existing['status'] === 'received') {
                throw new ConflictException('Purchase has already been received into inventory.');
            }
            if ($existing['status'] !== 'draft') {
                throw new ConflictException('Cancelled purchases cannot be received.');
            }

            if ($changes === []) {
                $this->checkSupplierBill($existing, $id);
            }
            $items = $this->purchases->getItems($id);
            if ($items === []) {
                throw new ValidationException(['items' => ['Purchase must have at least one item to receive.']]);
            }

            $this->purchases->updateStatus($id, 'received');
            $this->applyStockReceipt($id, (string) $existing['purchase_number'], $items);
            if ($payment !== null) {
                $this->recordPayment($id, $payment);
            }
        });

        return $this->getDetail($id);
    }

    public function cancel(int $id): array
    {
        Database::transaction(function (PDO $pdo) use ($id): void {
            $existing = $this->purchases->findByIdForUpdate($id);
            if ($existing === null) {
                throw new NotFoundException('Purchase not found.');
            }
            if ($existing['status'] === 'cancelled') {
                throw new ConflictException('Purchase is already cancelled.');
            }

            if ($existing['status'] === 'received') {
                if ($this->purchases->countCompletedPaymentsOrReturns($id) > 0) {
                    throw new ConflictException(
                        'Cannot cancel a purchase that has recorded payments or purchase returns.'
                    );
                }

                $items = $this->purchases->getItems($id);
                foreach ($items as $item) {
                    $productId = (int) $item['product_id'];
                    $lockedProduct = $this->products->findByIdForUpdate($productId);
                    if ($lockedProduct === null) {
                        throw new NotFoundException('Referenced product not found.');
                    }

                    $variantId = isset($item['variant_id']) && (int) $item['variant_id'] > 0 ? (int) $item['variant_id'] : null;
                    $lockedVariant = $variantId !== null
                        ? $this->variants->findByIdForUpdate($variantId)
                        : $this->variants->findDefaultForProductForUpdate($productId);
                    if ($lockedVariant === null) {
                        throw new NotFoundException('Referenced product variant not found.');
                    }
                    $resolvedVariantId = (int) $lockedVariant['id'];

                    $currentMilli = $this->toMilliUnits((string) $lockedVariant['current_stock']);
                    $qtyMilli = $this->toMilliUnits((string) $item['quantity']);
                    $newMilli = $currentMilli - $qtyMilli;

                    if ($newMilli < 0) {
                        throw new ValidationException([
                            'stock' => [
                                sprintf(
                                    'Cannot cancel purchase: reversing %s %s of %s (%s / %s) would result in negative stock.',
                                    $item['quantity'],
                                    $item['unit_short_name'],
                                    $item['product_name'],
                                    $lockedVariant['size'],
                                    $lockedVariant['colour']
                                ),
                            ],
                        ]);
                    }

                    $newStockFormatted = $this->fromMilliUnits($newMilli);
                    $this->variants->updateStock($resolvedVariantId, $newStockFormatted);
                    $this->variants->syncProductTotalStock($productId);

                    $this->inventory->insertMovement([
                        'product_id' => $productId,
                        'variant_id' => $resolvedVariantId,
                        'movement_type' => 'purchase_cancel',
                        'quantity_change' => '-' . $this->fromMilliUnits($qtyMilli),
                        'balance_after' => $newStockFormatted,
                        'unit_cost' => $item['unit_cost'],
                        'reference_type' => 'purchase',
                        'reference_id' => $id,
                        'notes' => "Stock reversed ({$lockedVariant['size']} / {$lockedVariant['colour']}) on purchase cancellation: " . $existing['purchase_number'],
                    ]);
                }
            }

            $this->purchases->updateStatus($id, 'cancelled');
        });

        return $this->getDetail($id);
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function prepareAndCalculateItems(
        array $rawItems,
        string $supplyType,
        bool $purchaseTaxInclusive,
        bool $autoRoundOff
    ): array {
        if ($rawItems === []) {
            throw new ValidationException(['items' => ['At least one purchase item is required.']]);
        }

        $calcInputs = [];
        $snapshots = [];

        foreach ($rawItems as $index => $rawItem) {
            if (!is_array($rawItem)) {
                throw new ValidationException(["items.{$index}" => ['Invalid purchase item format.']]);
            }

            $v = Validator::validate($rawItem, [
                'product_id' => 'required|integer|min_value:1',
                'variant_id' => 'nullable|integer|min_value:1',
                'quantity' => 'required|integer|positive|max_value:1000000',
                'unit_cost' => 'required|decimal:2|min_value:0|max_value:99999999.99',
                'discount_percent' => 'nullable|decimal:2|min_value:0|max_value:100',
                'gst_rate' => 'nullable|decimal:2|min_value:0|max_value:100',
                'is_tax_inclusive' => 'nullable|boolean',
            ]);

            $product = $this->products->findById((int) $v['product_id']);
            if ($product === null) {
                throw new ValidationException([
                    "items.{$index}.product_id" => ['Selected product does not exist.'],
                ]);
            }

            $variant = isset($v['variant_id']) && (int) $v['variant_id'] > 0
                ? $this->variants->findById((int) $v['variant_id'])
                : null;
            if (isset($v['variant_id']) && (int) $v['variant_id'] > 0 && ($variant === null || (int) $variant['product_id'] !== (int) $product['id'])) {
                throw new ValidationException([
                    "items.{$index}.variant_id" => ['Selected product variant does not belong to this product.'],
                ]);
            }
            if ($variant === null) {
                $existingVars = $this->variants->findByProductId((int) $product['id']);
                $variant = $existingVars[0] ?? null;
            }

            $gstRate = array_key_exists('gst_rate', $v) ? $v['gst_rate'] : $product['gst_rate'];
            $isInclusive = array_key_exists('is_tax_inclusive', $v)
                ? (bool) $v['is_tax_inclusive']
                : $purchaseTaxInclusive;

            $calcInputs[] = [
                'quantity' => $v['quantity'],
                'unit_price' => $v['unit_cost'],
                'discount_percent' => $v['discount_percent'] ?? '0.00',
                'gst_rate' => $gstRate,
                'tax_type' => $product['tax_type'],
                'is_tax_inclusive' => $isInclusive,
            ];

            $snapshots[] = [
                'product_id' => (int) $product['id'],
                'variant_id' => $variant !== null ? (int) $variant['id'] : null,
                'product_name' => (string) $product['name'],
                'sku' => (string) ($variant['variant_sku'] ?? $product['sku']),
                'size_snapshot' => $variant['size'] ?? null,
                'colour_snapshot' => $variant['colour'] ?? null,
                'hsn_code' => $product['hsn_code'],
                'unit_short_name' => (string) $product['unit_short_name'],
            ];
        }

        $calc = GstCalculator::calculate($calcInputs, $supplyType, $autoRoundOff);
        $merged = [];
        foreach ($calc['items'] as $idx => $calcItem) {
            $merged[] = array_merge($snapshots[$idx], $calcItem);
        }

        return [$merged, $calc];
    }

    private function applyStockReceipt(int $purchaseId, string $purchaseNumber, array $items): void
    {
        foreach ($items as $item) {
            $productId = (int) $item['product_id'];
            $lockedProduct = $this->products->findByIdForUpdate($productId);
            if ($lockedProduct === null) {
                throw new NotFoundException('Referenced product not found.');
            }

            $variantId = isset($item['variant_id']) && (int) $item['variant_id'] > 0 ? (int) $item['variant_id'] : null;
            $lockedVariant = $variantId !== null
                ? $this->variants->findByIdForUpdate($variantId)
                : $this->variants->findDefaultForProductForUpdate($productId);
            if ($lockedVariant === null) {
                throw new NotFoundException('Referenced product variant not found.');
            }
            if (!$lockedProduct['is_active'] || !$lockedVariant['is_active'] || (int) $lockedVariant['product_id'] !== $productId) {
                throw new ValidationException(['items' => ['A selected product or variant is no longer available. Check the purchase lines.']]);
            }
            $resolvedVariantId = (int) $lockedVariant['id'];

            $currentMilli = $this->toMilliUnits((string) $lockedVariant['current_stock']);
            $qtyMilli = $this->toMilliUnits((string) $item['quantity']);
            $newMilli = $currentMilli + $qtyMilli;
            $newStockFormatted = $this->fromMilliUnits($newMilli);

            $this->variants->updateStock($resolvedVariantId, $newStockFormatted);
            $this->variants->syncProductTotalStock($productId);

            $unitCost = $item['unit_cost'] ?? $item['unit_price'];
            $this->inventory->insertMovement([
                'product_id' => $productId,
                'variant_id' => $resolvedVariantId,
                'movement_type' => 'purchase',
                'quantity_change' => $this->fromMilliUnits($qtyMilli),
                'balance_after' => $newStockFormatted,
                'unit_cost' => $unitCost,
                'reference_type' => 'purchase',
                'reference_id' => $purchaseId,
                'notes' => "Stock received ({$lockedVariant['size']} / {$lockedVariant['colour']}) via purchase {$purchaseNumber}",
            ]);
        }
    }

    private function resolveSupplyType(?string $requested, ?string $supplierStateCode): string
    {
        if ($requested === 'intra_state' || $requested === 'inter_state') {
            return $requested;
        }

        $companyStateCode = $this->purchases->getCompanyStateCode();
        if ($companyStateCode !== null && $supplierStateCode !== null && trim($supplierStateCode) !== '') {
            return $companyStateCode === trim($supplierStateCode) ? 'intra_state' : 'inter_state';
        }

        return 'intra_state';
    }

    private function toMilliUnits(string $value): int
    {
        return (int) round(((float) $value) * 1000);
    }

    private function fromMilliUnits(int $milli): string
    {
        return (string) (int) round($milli / 1000);
    }
}
