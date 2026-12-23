<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\CustomerRepository;
use App\Models\InventoryRepository;
use App\Models\InvoiceRepository;
use App\Models\ProductRepository;
use App\Models\ProductVariantRepository;
use App\Validators\Validator;
use PDO;

final class InvoiceService
{
    private InvoiceRepository $invoices;
    private CustomerRepository $customers;
    private ProductRepository $products;
    private InventoryRepository $inventory;
    private ProductVariantRepository $variants;

    public function __construct(
        ?InvoiceRepository $invoices = null,
        ?CustomerRepository $customers = null,
        ?ProductRepository $products = null,
        ?InventoryRepository $inventory = null,
        ?ProductVariantRepository $variants = null
    ) {
        $this->invoices = $invoices ?? new InvoiceRepository();
        $this->customers = $customers ?? new CustomerRepository();
        $this->products = $products ?? new ProductRepository();
        $this->inventory = $inventory ?? new InventoryRepository();
        $this->variants = $variants ?? new ProductVariantRepository();
    }

    public function list(array $filters): array
    {
        return $this->invoices->paginate($filters);
    }

    public function getDetail(int $id): array
    {
        $invoice = $this->invoices->findById($id);
        if ($invoice === null) {
            throw new NotFoundException('Invoice not found.');
        }

        $items = $this->invoices->getItems($id);
        $salesReturns = $this->invoices->getSalesReturns($id);

        $soldQty = 0.0;
        $returnedQty = 0.0;
        foreach ($items as $it) {
            $soldQty += (float) ($it['quantity'] ?? 0);
            $returnedQty += (float) ($it['returned_quantity'] ?? 0);
        }
        $returnedAmount = 0.0;
        foreach ($salesReturns as $sr) {
            $returnedAmount += (float) ($sr['total_amount'] ?? 0);
        }

        $returnStatus = 'none';
        if ($returnedQty > 0.0001 || $returnedAmount > 0.001) {
            $returnStatus = ($soldQty > 0 && $returnedQty >= ($soldQty - 0.0001)) ? 'full' : 'partial';
        }

        $invoice['items'] = $items;
        $invoice['stock_movements'] = $this->invoices->getMovements($id);
        $invoice['payments'] = $this->invoices->getPayments($id);
        $invoice['sales_returns'] = $salesReturns;
        $invoice['returned_amount'] = number_format($returnedAmount, 2, '.', '');
        $invoice['net_total_amount'] = number_format(max(0, (float) $invoice['total_amount'] - $returnedAmount), 2, '.', '');
        $invoice['return_status'] = $returnStatus;

        return $invoice;
    }

    public function create(array $data): array
    {
        [$customerId, $custName, $custGstin, $custStateCode] = $this->resolveCustomer($data['customer_id'] ?? null);

        $status = $data['status'] ?? 'finalized';
        $supplyType = $this->resolveSupplyType($data['supply_type'] ?? null, $custStateCode);
        $isTaxInclusive = (bool) ($data['is_tax_inclusive'] ?? false);
        $autoRoundOff = (bool) ($data['auto_round_off'] ?? false);
        $discountType = $data['discount_type'] ?? 'none';
        $discountValue = number_format((float) ($data['discount_value'] ?? 0), 2, '.', '');
        if (!empty($data['due_date']) && (string) $data['due_date'] < (string) $data['invoice_date']) {
            throw new ValidationException(['due_date' => ['Due date cannot be earlier than invoice date.']]);
        }
        if ($discountType === 'percent' && (float) $discountValue > 100.0) {
            throw new ValidationException(['discount_value' => ['Percentage discount cannot exceed 100%.']]);
        }

        [$preparedItems, $calc] = $this->prepareAndCalculateItems(
            $data['items'],
            $supplyType,
            $isTaxInclusive,
            $autoRoundOff,
            $discountType,
            $discountValue
        );

        $invoiceId = Database::transaction(function (PDO $pdo) use (
            $data,
            $customerId,
            $custName,
            $custGstin,
            $custStateCode,
            $status,
            $supplyType,
            $isTaxInclusive,
            $discountType,
            $discountValue,
            $preparedItems,
            $calc
        ): int {
            $invoiceNumber = $status === 'finalized'
                ? $this->invoices->nextInvoiceNumber()
                : $this->invoices->generateDraftNumber();

            $id = $this->invoices->insertHeader([
                'customer_id' => $customerId,
                'invoice_number' => $invoiceNumber,
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'] ?? null,
                'supply_type' => $supplyType,
                'is_tax_inclusive' => $isTaxInclusive,
                'customer_name_snapshot' => $custName,
                'customer_gstin_snapshot' => $custGstin,
                'customer_state_code_snapshot' => $custStateCode,
                'subtotal' => $calc['subtotal'],
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $calc['discount_amount'],
                'taxable_amount' => $calc['taxable_amount'],
                'cgst_amount' => $calc['cgst_amount'],
                'sgst_amount' => $calc['sgst_amount'],
                'igst_amount' => $calc['igst_amount'],
                'round_off' => $calc['round_off'],
                'total_amount' => $calc['total_amount'],
                'status' => $status,
                'notes' => $data['notes'] ?? null,
                'business_profile_snapshot' => $this->buildBusinessProfileSnapshot(),
            ]);

            foreach ($preparedItems as $item) {
                $this->invoices->insertItem($id, $item);
            }

            if ($status === 'finalized') {
                $this->deductInventoryForItems($id, $invoiceNumber, $preparedItems);
            }

            return $id;
        });

        $detail = $this->getDetail($invoiceId);
        AuditService::log(
            'invoice.created',
            'invoice',
            $invoiceId,
            "Invoice {$detail['invoice_number']} ({$detail['status']}) created for {$detail['customer_name_snapshot']} — Total ₹{$detail['total_amount']}",
            null,
            ['invoice_number' => $detail['invoice_number'], 'status' => $detail['status'], 'total_amount' => $detail['total_amount']]
        );
        return $detail;
    }

    public function updateDraft(int $id, array $data): array
    {
        [$customerId, $custName, $custGstin, $custStateCode] = $this->resolveCustomer($data['customer_id'] ?? null);

        $supplyType = $this->resolveSupplyType($data['supply_type'] ?? null, $custStateCode);
        $isTaxInclusive = (bool) ($data['is_tax_inclusive'] ?? false);
        $autoRoundOff = (bool) ($data['auto_round_off'] ?? false);
        $discountType = $data['discount_type'] ?? 'none';
        $discountValue = number_format((float) ($data['discount_value'] ?? 0), 2, '.', '');
        if (!empty($data['due_date']) && (string) $data['due_date'] < (string) $data['invoice_date']) {
            throw new ValidationException(['due_date' => ['Due date cannot be earlier than invoice date.']]);
        }
        if ($discountType === 'percent' && (float) $discountValue > 100.0) {
            throw new ValidationException(['discount_value' => ['Percentage discount cannot exceed 100%.']]);
        }

        [$preparedItems, $calc] = $this->prepareAndCalculateItems(
            $data['items'],
            $supplyType,
            $isTaxInclusive,
            $autoRoundOff,
            $discountType,
            $discountValue
        );

        Database::transaction(function (PDO $pdo) use (
            $id,
            $customerId,
            $custName,
            $custGstin,
            $custStateCode,
            $data,
            $supplyType,
            $isTaxInclusive,
            $discountType,
            $discountValue,
            $preparedItems,
            $calc
        ): void {
            $existing = $this->invoices->findByIdForUpdate($id);
            if ($existing === null) {
                throw new NotFoundException('Invoice not found.');
            }
            if ($existing['status'] !== 'draft') {
                throw new ConflictException('Only draft invoices can be edited.');
            }

            $this->invoices->updateHeader($id, [
                'customer_id' => $customerId,
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'] ?? null,
                'supply_type' => $supplyType,
                'is_tax_inclusive' => $isTaxInclusive,
                'customer_name_snapshot' => $custName,
                'customer_gstin_snapshot' => $custGstin,
                'customer_state_code_snapshot' => $custStateCode,
                'subtotal' => $calc['subtotal'],
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $calc['discount_amount'],
                'taxable_amount' => $calc['taxable_amount'],
                'cgst_amount' => $calc['cgst_amount'],
                'sgst_amount' => $calc['sgst_amount'],
                'igst_amount' => $calc['igst_amount'],
                'round_off' => $calc['round_off'],
                'total_amount' => $calc['total_amount'],
                'notes' => $data['notes'] ?? null,
            ]);

            $this->invoices->deleteItems($id);
            foreach ($preparedItems as $item) {
                $this->invoices->insertItem($id, $item);
            }
        });

        return $this->getDetail($id);
    }

    public function finalizeDraft(int $id): array
    {
        Database::transaction(function (PDO $pdo) use ($id): void {
            $existing = $this->invoices->findByIdForUpdate($id);
            if ($existing === null) {
                throw new NotFoundException('Invoice not found.');
            }
            if ($existing['status'] === 'finalized') {
                throw new ConflictException('Invoice is already finalized.');
            }
            if ($existing['status'] !== 'draft') {
                throw new ConflictException('Cancelled invoices cannot be finalized.');
            }

            $items = $this->invoices->getItems($id);
            if ($items === []) {
                throw new ValidationException(['items' => ['Invoice must have at least one item to finalize.']]);
            }

            $invoiceNumber = $this->invoices->nextInvoiceNumber();
            $this->deductInventoryForItems($id, $invoiceNumber, $items);
            $this->invoices->markFinalized($id, $invoiceNumber);
        });

        $detail = $this->getDetail($id);
        AuditService::log(
            'invoice.finalized',
            'invoice',
            $id,
            "Draft finalized as {$detail['invoice_number']} — Total ₹{$detail['total_amount']}",
            ['status' => 'draft'],
            ['invoice_number' => $detail['invoice_number'], 'status' => 'finalized', 'total_amount' => $detail['total_amount']]
        );
        return $detail;
    }

    public function cancel(int $id, ?string $reason = null): array
    {
        Database::transaction(function (PDO $pdo) use ($id, $reason): void {
            $existing = $this->invoices->findByIdForUpdate($id);
            if ($existing === null) {
                throw new NotFoundException('Invoice not found.');
            }
            if ($existing['status'] === 'cancelled') {
                throw new ConflictException('Invoice is already cancelled.');
            }

            if ($existing['status'] === 'finalized') {
                if ($this->invoices->countCompletedPaymentsOrReturns($id) > 0) {
                    throw new ConflictException(
                        'Cannot cancel an invoice that has recorded payments or sales returns.'
                    );
                }

                $items = $this->invoices->getItems($id);
                // Lock variants/products in consistent ascending order to prevent deadlocks
                usort($items, static fn (array $a, array $b): int => ((int) ($a['variant_id'] ?? $a['product_id'])) <=> ((int) ($b['variant_id'] ?? $b['product_id'])));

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
                    $newMilli = $currentMilli + $qtyMilli;
                    $newStockFormatted = $this->fromMilliUnits($newMilli);

                    $this->variants->updateStock($resolvedVariantId, $newStockFormatted);
                    $this->variants->syncProductTotalStock($productId);

                    $this->inventory->insertMovement([
                        'product_id' => $productId,
                        'variant_id' => $resolvedVariantId,
                        'movement_type' => 'invoice_cancel',
                        'quantity_change' => $this->fromMilliUnits($qtyMilli),
                        'balance_after' => $newStockFormatted,
                        'unit_cost' => $lockedProduct['cost_price'],
                        'reference_type' => 'invoice',
                        'reference_id' => $id,
                        'notes' => "Stock restored ({$lockedVariant['size']} / {$lockedVariant['colour']}) on invoice cancellation: " . $existing['invoice_number'],
                    ]);
                }
            }

            $this->invoices->markCancelled($id, $reason);
        });

        $detail = $this->getDetail($id);
        AuditService::log(
            'invoice.cancelled',
            'invoice',
            $id,
            "Invoice {$detail['invoice_number']} cancelled",
            null,
            ['status' => 'cancelled', 'cancel_reason' => $reason]
        );
        return $detail;
    }

    /**
     * @return array{0: ?int, 1: string, 2: ?string, 3: ?string}
     */
    private function resolveCustomer(mixed $rawCustomerId): array
    {
        if ($rawCustomerId === null || $rawCustomerId === '') {
            return [null, 'Walk-in Customer', null, null];
        }

        $customer = $this->customers->findById((int) $rawCustomerId);
        if ($customer === null) {
            throw new ValidationException(['customer_id' => ['Selected customer does not exist.']]);
        }

        return [
            (int) $customer['id'],
            (string) $customer['name'],
            $customer['gstin'] ?: null,
            $customer['state_code'] ?: null,
        ];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function prepareAndCalculateItems(
        array $rawItems,
        string $supplyType,
        bool $invoiceTaxInclusive,
        bool $autoRoundOff,
        string $discountType,
        string $discountValue
    ): array {
        if ($rawItems === []) {
            throw new ValidationException(['items' => ['At least one invoice item is required.']]);
        }

        $calcInputs = [];
        $snapshots = [];

        foreach ($rawItems as $index => $rawItem) {
            if (!is_array($rawItem)) {
                throw new ValidationException(["items.{$index}" => ['Invalid invoice item format.']]);
            }

            $v = Validator::validate($rawItem, [
                'product_id' => 'required|integer|min_value:1',
                'variant_id' => 'nullable|integer|min_value:1',
                'quantity' => 'required|integer|positive|max_value:1000000',
                'unit_price' => 'required|decimal:2|min_value:0|max_value:99999999.99',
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
                : $invoiceTaxInclusive;

            $calcInputs[] = [
                'quantity' => $v['quantity'],
                'unit_price' => $v['unit_price'],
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
                'tax_type' => (string) $product['tax_type'],
                'is_tax_inclusive' => $isInclusive,
            ];
        }

        $calc = GstCalculator::calculate($calcInputs, $supplyType, $autoRoundOff, $discountType, $discountValue);
        $merged = [];
        foreach ($calc['items'] as $idx => $calcItem) {
            $merged[] = array_merge($snapshots[$idx], $calcItem);
        }

        return [$merged, $calc];
    }

    private function deductInventoryForItems(int $invoiceId, string $invoiceNumber, array $items): void
    {
        // Aggregate quantities by (product_id, variant_id) and lock in ascending order to prevent deadlocks
        $buckets = [];
        foreach ($items as $item) {
            $pid = (int) $item['product_id'];
            $vid = isset($item['variant_id']) && (int) $item['variant_id'] > 0 ? (int) $item['variant_id'] : 0;
            $key = "{$pid}:{$vid}";
            if (!isset($buckets[$key])) {
                $buckets[$key] = ['product_id' => $pid, 'variant_id' => $vid, 'qty_milli' => 0];
            }
            $buckets[$key]['qty_milli'] += $this->toMilliUnits((string) $item['quantity']);
        }
        ksort($buckets);

        foreach ($buckets as $bucket) {
            $productId = $bucket['product_id'];
            $qtyMilli = $bucket['qty_milli'];
            $lockedProduct = $this->products->findByIdForUpdate($productId);
            if ($lockedProduct === null) {
                throw new NotFoundException('Referenced product not found.');
            }

            $lockedVariant = $bucket['variant_id'] > 0
                ? $this->variants->findByIdForUpdate($bucket['variant_id'])
                : $this->variants->findDefaultForProductForUpdate($productId);
            if ($lockedVariant === null) {
                throw new NotFoundException('Referenced product variant not found.');
            }
            $resolvedVariantId = (int) $lockedVariant['id'];

            $currentMilli = $this->toMilliUnits((string) $lockedVariant['current_stock']);
            $newMilli = $currentMilli - $qtyMilli;

            if ($newMilli < 0) {
                throw new ValidationException([
                    'stock' => [
                        sprintf(
                            'Insufficient stock for %s (%s / %s). Available: %s, Requested: %s.',
                            $lockedProduct['name'],
                            $lockedVariant['size'],
                            $lockedVariant['colour'],
                            $this->fromMilliUnits($currentMilli),
                            $this->fromMilliUnits($qtyMilli)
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
                'movement_type' => 'sale',
                'quantity_change' => '-' . $this->fromMilliUnits($qtyMilli),
                'balance_after' => $newStockFormatted,
                'unit_cost' => $lockedProduct['cost_price'],
                'reference_type' => 'invoice',
                'reference_id' => $invoiceId,
                'notes' => "Stock deducted ({$lockedVariant['size']} / {$lockedVariant['colour']}) on invoice {$invoiceNumber}",
            ]);
        }
    }

    private function resolveSupplyType(?string $requested, ?string $customerStateCode): string
    {
        if ($requested === 'intra_state' || $requested === 'inter_state') {
            return $requested;
        }

        $company = $this->invoices->getCompanySettings();
        $companyStateCode = isset($company['state_code']) ? trim((string) $company['state_code']) : '';

        if ($companyStateCode !== '' && $customerStateCode !== null && trim($customerStateCode) !== '') {
            return $companyStateCode === trim($customerStateCode) ? 'intra_state' : 'inter_state';
        }

        return 'intra_state';
    }

    private function buildBusinessProfileSnapshot(): string
    {
        $company = $this->invoices->getCompanySettings();
        $invoiceSettings = $this->invoices->getInvoiceSettings();
        $snapshot = [
            'company_name' => $company['company_name'] ?? 'SIMRAN COLLECTION',
            'invoice_header_name' => $company['invoice_header_name'] ?? null,
            'authorized_signatory_label' => array_key_exists('authorized_signatory_label', $company) && $company['authorized_signatory_label'] !== null
                ? (string) $company['authorized_signatory_label']
                : 'Authorized Signatory',
            'tagline' => $company['tagline'] ?? null,
            'legal_name' => $company['legal_name'] ?? null,
            'gstin' => $company['gstin'] ?? null,
            'pan' => $company['pan'] ?? null,
            'state_name' => $company['state_name'] ?? null,
            'state_code' => $company['state_code'] ?? null,
            'phone' => $company['phone'] ?? null,
            'email' => $company['email'] ?? null,
            'website' => $company['website'] ?? null,
            'address_line1' => $company['address_line1'] ?? null,
            'address_line2' => $company['address_line2'] ?? null,
            'city' => $company['city'] ?? null,
            'pincode' => $company['pincode'] ?? null,
            'country' => $company['country'] ?? 'India',
            'logo_path' => $company['logo_path'] ?? null,
            'show_invoice_logo' => array_key_exists('show_invoice_logo', $company) ? (bool) (int) $company['show_invoice_logo'] : true,
            'show_business_address' => array_key_exists('show_business_address', $company) ? (bool) (int) $company['show_business_address'] : true,
            'show_contact_details' => array_key_exists('show_contact_details', $company) ? (bool) (int) $company['show_contact_details'] : true,
            'show_gstin' => array_key_exists('show_gstin', $company) ? (bool) (int) $company['show_gstin'] : true,
            'show_tagline' => array_key_exists('show_tagline', $company) ? (bool) (int) $company['show_tagline'] : true,
            'footer_note' => $invoiceSettings['footer_note'] ?? null,
            'terms_and_conditions' => $invoiceSettings['terms_and_conditions'] ?? null,
            'bank_name' => $invoiceSettings['bank_name'] ?? null,
            'bank_account_number' => $invoiceSettings['bank_account_number'] ?? null,
            'bank_ifsc' => $invoiceSettings['bank_ifsc'] ?? null,
            'upi_id' => $invoiceSettings['upi_id'] ?? null,
        ];

        return json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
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
