<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Exceptions\BadRequestException;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\CategoryRepository;
use App\Models\InventoryRepository;
use App\Models\ProductDocumentRepository;
use App\Models\ProductPriceHistoryRepository;
use App\Models\ProductRepository;
use App\Models\ProductVariantRepository;
use App\Models\SettingsRepository;
use App\Models\UnitRepository;
use App\Validators\Validator;
use finfo;
use PDO;

final class ProductService
{
    public const ALLOWED_DOCUMENT_CATEGORIES = [
        'Product Catalogue',
        'Fabric Details',
        'Supplier Invoice',
        'Design Reference',
        'Other',
    ];

    private ProductRepository $products;
    private CategoryRepository $categories;
    private UnitRepository $units;
    private InventoryRepository $inventory;
    private ProductVariantRepository $variants;
    private ProductDocumentRepository $documents;
    private ProductPriceHistoryRepository $priceHistory;

    public function __construct(
        ?ProductRepository $products = null,
        ?CategoryRepository $categories = null,
        ?UnitRepository $units = null,
        ?InventoryRepository $inventory = null,
        ?ProductVariantRepository $variants = null,
        ?ProductDocumentRepository $documents = null,
        ?ProductPriceHistoryRepository $priceHistory = null
    ) {
        $this->products = $products ?? new ProductRepository();
        $this->categories = $categories ?? new CategoryRepository();
        $this->units = $units ?? new UnitRepository();
        $this->inventory = $inventory ?? new InventoryRepository();
        $this->variants = $variants ?? new ProductVariantRepository();
        $this->documents = $documents ?? new ProductDocumentRepository();
        $this->priceHistory = $priceHistory ?? new ProductPriceHistoryRepository();
    }

    public static function calculateSellingPrice(float $costPrice, float $profitPercent): string
    {
        $costPaise = (int) round($costPrice * 100);
        $profitBps = (int) round($profitPercent * 100); // e.g. 7.00% -> 700
        $sellingPaise = (int) round($costPaise + ($costPaise * $profitBps) / 10000);
        return number_format($sellingPaise / 100, 2, '.', '');
    }

    public function generateNextSku(string $prefix = 'CL'): array
    {
        return ['sku' => $this->products->generateNextSku($prefix)];
    }

    public function list(array $filters): array
    {
        return $this->products->paginate($filters);
    }

    public function getDetail(int $id): array
    {
        $product = $this->products->findById($id);
        if ($product === null) {
            throw new NotFoundException('Product not found.');
        }

        $movements = $this->inventory->getMovementsByProduct($id, 10);
        $product['recent_movements'] = $movements;
        $product['variants'] = $this->variants->findByProductId($id);
        $product['documents'] = $this->documents->findByProductId($id);
        $product['price_history'] = $this->priceHistory->findByProductId($id, 50);

        return $product;
    }

    /**
     * Look up a single product variant by its unique permanent barcode ID.
     *
     * @return array<string, mixed>
     */
    public function lookupByBarcode(string $barcode): array
    {
        $clean = trim($barcode);
        if ($clean === '' || strlen($clean) > 64) {
            throw new ValidationException(['barcode' => ['A valid barcode ID is required.']]);
        }

        $variant = $this->variants->findByBarcode($clean);
        if ($variant === null) {
            throw new NotFoundException("No product variant found for barcode '{$clean}'.");
        }

        return $variant;
    }

    public function create(array $data, ?string $actor = null): array
    {
        $this->assertReferencesAndUniqueness($data);

        $profitPercentVal = isset($data['profit_percent']) && $data['profit_percent'] !== ''
            ? (float) $data['profit_percent']
            : 7.00;
        $profitPercent = number_format($profitPercentVal, 2, '.', '');
        $isOverridden = !empty($data['is_selling_price_overridden']);
        $costFloat = (float) $data['cost_price'];
        $costPrice = number_format($costFloat, 2, '.', '');
        $sellingPrice = $isOverridden
            ? number_format((float) $data['selling_price'], 2, '.', '')
            : self::calculateSellingPrice($costFloat, $profitPercentVal);

        $rawVariants = is_array($data['variants'] ?? null) ? $data['variants'] : [];
        $normalizedVariants = $this->normalizeAndValidateVariants(
            $rawVariants,
            $data['sku'],
            (float) ($data['min_stock_level'] ?? 0),
            $profitPercentVal
        );
        [$jumpEnabled, $jumpBasePrice, $jumpStep, $normalizedVariants] = $this->applyPriceJumpingToVariants(
            $data,
            $normalizedVariants,
            $sellingPrice
        );

        $openingStock = (string) (int) ($data['opening_stock'] ?? 0);
        if ($normalizedVariants !== []) {
            $sumQty = 0;
            foreach ($normalizedVariants as $v) {
                $sumQty += (int) $v['opening_stock'];
            }
            $openingStock = (string) $sumQty;
        }

        $productId = Database::transaction(function (PDO $pdo) use ($data, $openingStock, $costPrice, $profitPercent, $sellingPrice, $isOverridden, $jumpEnabled, $jumpBasePrice, $jumpStep, $normalizedVariants, $actor): int {
            $id = $this->products->insert([
                'category_id' => (int) $data['category_id'],
                'unit_id' => (int) $data['unit_id'],
                'sku' => $data['sku'],
                'barcode' => $data['barcode'] ?? null,
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'hsn_code' => $data['hsn_code'] ?? null,
                'cost_price' => $costPrice,
                'profit_percent' => $profitPercent,
                'selling_price' => $sellingPrice,
                'is_selling_price_overridden' => $isOverridden,
                'price_jump_enabled' => $jumpEnabled,
                'price_jump_base_price' => $jumpBasePrice,
                'price_jump_step' => $jumpStep,
                'mrp' => isset($data['mrp']) ? number_format((float) $data['mrp'], 2, '.', '') : null,
                'gst_rate' => number_format((float) ($data['gst_rate'] ?? 0), 2, '.', ''),
                'is_tax_inclusive' => (bool) ($data['is_tax_inclusive'] ?? false),
                'tax_type' => $data['tax_type'] ?? 'taxable',
                'min_stock_level' => (string) (int) ($data['min_stock_level'] ?? 0),
                'current_stock' => $openingStock,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            ]);

            $this->priceHistory->insert([
                'product_id' => $id,
                'variant_id' => null,
                'previous_cost_price' => null,
                'new_cost_price' => $costPrice,
                'previous_profit_percent' => null,
                'new_profit_percent' => $profitPercent,
                'previous_selling_price' => null,
                'new_selling_price' => $sellingPrice,
                'was_manual_override' => false,
                'is_manual_override' => $isOverridden,
                'change_source' => 'product_create',
                'changed_by' => $actor,
            ]);

            if ($normalizedVariants !== []) {
                foreach ($normalizedVariants as $v) {
                    $variantId = $this->variants->create([
                        'product_id' => $id,
                        'size' => $v['size'],
                        'colour' => $v['colour'],
                        'colour_hex' => $v['colour_hex'],
                        'variant_sku' => $v['variant_sku'],
                        'cost_price' => $v['cost_price'],
                        'profit_percent' => $v['profit_percent'],
                        'selling_price' => $v['selling_price'],
                        'is_selling_price_overridden' => $v['is_selling_price_overridden'],
                        'mrp' => $v['mrp'],
                        'current_stock' => $v['opening_stock'],
                        'min_stock_level' => $v['min_stock_level'],
                        'is_active' => true,
                    ]);
                    if ((float) $v['opening_stock'] > 0) {
                        $this->inventory->insertMovement([
                            'product_id' => $id,
                            'variant_id' => $variantId,
                            'movement_type' => 'opening',
                            'quantity_change' => $v['opening_stock'],
                            'balance_after' => $v['opening_stock'],
                            'unit_cost' => $costPrice,
                            'reference_type' => 'product',
                            'reference_id' => $id,
                            'notes' => "Opening stock ({$v['size']} / {$v['colour']})",
                        ]);
                    }
                }
            } else {
                $defaultVariantId = $this->variants->create([
                    'product_id' => $id,
                    'size' => 'Default',
                    'colour' => 'Default',
                    'colour_hex' => '#64748b',
                    'variant_sku' => $data['sku'] . '-DEFAULT',
                    'current_stock' => $openingStock,
                    'min_stock_level' => (string) (int) ($data['min_stock_level'] ?? 0),
                    'is_active' => true,
                ]);
                if ((float) $openingStock > 0) {
                    $this->inventory->insertMovement([
                        'product_id' => $id,
                        'variant_id' => $defaultVariantId,
                        'movement_type' => 'opening',
                        'quantity_change' => $openingStock,
                        'balance_after' => $openingStock,
                        'unit_cost' => $costPrice,
                        'reference_type' => 'product',
                        'reference_id' => $id,
                        'notes' => 'Opening stock initialized on product creation',
                    ]);
                }
            }

            return $id;
        });

        return $this->getDetail($productId);
    }

    public function update(int $id, array $data, ?string $actor = null): array
    {
        $existing = $this->products->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Product not found.');
        }

        $this->assertReferencesAndUniqueness($data, $id);

        $profitPercentVal = array_key_exists('profit_percent', $data) && $data['profit_percent'] !== null && $data['profit_percent'] !== ''
            ? (float) $data['profit_percent']
            : (float) ($existing['profit_percent'] ?? 7.00);
        $profitPercent = number_format($profitPercentVal, 2, '.', '');
        $isOverridden = array_key_exists('is_selling_price_overridden', $data)
            ? (bool) $data['is_selling_price_overridden']
            : (bool) ($existing['is_selling_price_overridden'] ?? false);

        $costFloat = (float) $data['cost_price'];
        $costPrice = number_format($costFloat, 2, '.', '');
        $sellingPrice = $isOverridden
            ? number_format((float) $data['selling_price'], 2, '.', '')
            : self::calculateSellingPrice($costFloat, $profitPercentVal);

        $rawVariants = is_array($data['variants'] ?? null) ? $data['variants'] : [];
        $normalizedVariants = $this->normalizeAndValidateVariants(
            $rawVariants,
            $data['sku'],
            (float) ($data['min_stock_level'] ?? $existing['min_stock_level']),
            $profitPercentVal
        );
        [$jumpEnabled, $jumpBasePrice, $jumpStep, $normalizedVariants] = $this->applyPriceJumpingToVariants(
            $data,
            $normalizedVariants,
            $sellingPrice,
            $existing
        );

        Database::transaction(function () use ($id, $data, $existing, $normalizedVariants, $costPrice, $profitPercent, $sellingPrice, $isOverridden, $jumpEnabled, $jumpBasePrice, $jumpStep, $actor): void {
            $this->products->update($id, [
                'category_id' => (int) $data['category_id'],
                'unit_id' => (int) $data['unit_id'],
                'sku' => $data['sku'],
                'barcode' => array_key_exists('barcode', $data) ? $data['barcode'] : $existing['barcode'],
                'name' => $data['name'],
                'description' => array_key_exists('description', $data) ? $data['description'] : $existing['description'],
                'hsn_code' => array_key_exists('hsn_code', $data) ? $data['hsn_code'] : $existing['hsn_code'],
                'cost_price' => $costPrice,
                'profit_percent' => $profitPercent,
                'selling_price' => $sellingPrice,
                'is_selling_price_overridden' => $isOverridden,
                'price_jump_enabled' => $jumpEnabled,
                'price_jump_base_price' => $jumpBasePrice,
                'price_jump_step' => $jumpStep,
                'mrp' => array_key_exists('mrp', $data)
                    ? ($data['mrp'] !== null ? number_format((float) $data['mrp'], 2, '.', '') : null)
                    : $existing['mrp'],
                'gst_rate' => number_format((float) ($data['gst_rate'] ?? $existing['gst_rate']), 2, '.', ''),
                'is_tax_inclusive' => array_key_exists('is_tax_inclusive', $data)
                    ? (bool) $data['is_tax_inclusive']
                    : (bool) $existing['is_tax_inclusive'],
                'tax_type' => $data['tax_type'] ?? $existing['tax_type'],
                'min_stock_level' => (string) (int) ($data['min_stock_level'] ?? $existing['min_stock_level']),
                'is_active' => array_key_exists('is_active', $data)
                    ? (bool) $data['is_active']
                    : (bool) $existing['is_active'],
            ]);

            $prevCost = number_format((float) ($existing['cost_price'] ?? 0), 2, '.', '');
            $prevProfit = number_format((float) ($existing['profit_percent'] ?? 7), 2, '.', '');
            $prevSell = number_format((float) ($existing['selling_price'] ?? 0), 2, '.', '');
            $wasOverride = (bool) ($existing['is_selling_price_overridden'] ?? false);

            if (
                $prevCost !== $costPrice ||
                $prevProfit !== $profitPercent ||
                $prevSell !== $sellingPrice ||
                $wasOverride !== $isOverridden
            ) {
                $this->priceHistory->insert([
                    'product_id' => $id,
                    'variant_id' => null,
                    'previous_cost_price' => $prevCost,
                    'new_cost_price' => $costPrice,
                    'previous_profit_percent' => $prevProfit,
                    'new_profit_percent' => $profitPercent,
                    'previous_selling_price' => $prevSell,
                    'new_selling_price' => $sellingPrice,
                    'was_manual_override' => $wasOverride,
                    'is_manual_override' => $isOverridden,
                    'change_source' => 'product_edit',
                    'changed_by' => $actor,
                ]);
            }

            if ($normalizedVariants !== []) {
                foreach ($normalizedVariants as $v) {
                    $existingVar = $this->variants->findByCombo($id, $v['size'], $v['colour']);
                    if ($existingVar !== null) {
                        $this->variants->updateVariantMeta((int) $existingVar['id'], [
                            'colour_hex' => $v['colour_hex'],
                            'cost_price' => $v['cost_price'],
                            'profit_percent' => $v['profit_percent'],
                            'selling_price' => $v['selling_price'],
                            'is_selling_price_overridden' => $v['is_selling_price_overridden'],
                            'mrp' => $v['mrp'],
                            'min_stock_level' => $v['min_stock_level'],
                            'is_active' => $v['is_active'],
                        ]);

                        $vPrevCost = $existingVar['cost_price'] !== null ? number_format((float) $existingVar['cost_price'], 2, '.', '') : null;
                        $vPrevSell = $existingVar['selling_price'] !== null ? number_format((float) $existingVar['selling_price'], 2, '.', '') : null;
                        $vPrevProf = $existingVar['profit_percent'] !== null ? number_format((float) $existingVar['profit_percent'], 2, '.', '') : null;
                        $vWasOver = (bool) ($existingVar['is_selling_price_overridden'] ?? false);

                        if (
                            $vPrevCost !== $v['cost_price'] ||
                            $vPrevSell !== $v['selling_price'] ||
                            $vPrevProf !== $v['profit_percent'] ||
                            $vWasOver !== $v['is_selling_price_overridden']
                        ) {
                            $this->priceHistory->insert([
                                'product_id' => $id,
                                'variant_id' => (int) $existingVar['id'],
                                'previous_cost_price' => $vPrevCost,
                                'new_cost_price' => $v['cost_price'],
                                'previous_profit_percent' => $vPrevProf,
                                'new_profit_percent' => $v['profit_percent'],
                                'previous_selling_price' => $vPrevSell,
                                'new_selling_price' => $v['selling_price'],
                                'was_manual_override' => $vWasOver,
                                'is_manual_override' => $v['is_selling_price_overridden'],
                                'change_source' => 'variant_edit',
                                'changed_by' => $actor,
                            ]);
                        }
                    } else {
                        $variantId = $this->variants->create([
                            'product_id' => $id,
                            'size' => $v['size'],
                            'colour' => $v['colour'],
                            'colour_hex' => $v['colour_hex'],
                            'variant_sku' => $v['variant_sku'],
                            'cost_price' => $v['cost_price'],
                            'profit_percent' => $v['profit_percent'],
                            'selling_price' => $v['selling_price'],
                            'is_selling_price_overridden' => $v['is_selling_price_overridden'],
                            'mrp' => $v['mrp'],
                            'current_stock' => $v['opening_stock'],
                            'min_stock_level' => $v['min_stock_level'],
                            'is_active' => $v['is_active'],
                        ]);
                        if ((float) $v['opening_stock'] > 0) {
                            $this->inventory->insertMovement([
                                'product_id' => $id,
                                'variant_id' => $variantId,
                                'movement_type' => 'opening',
                                'quantity_change' => $v['opening_stock'],
                                'balance_after' => $v['opening_stock'],
                                'unit_cost' => $costPrice,
                                'reference_type' => 'product',
                                'reference_id' => $id,
                                'notes' => "Opening stock ({$v['size']} / {$v['colour']})",
                            ]);
                        }
                    }
                }
                $this->variants->syncProductTotalStock($id);
            }
        });

        return $this->getDetail($id);
    }

    /**
     * @param list<array<string, mixed>> $rawVariants
     * @return list<array<string, mixed>>
     */
    private function normalizeAndValidateVariants(array $rawVariants, string $baseSku, float $defaultMinStock, float $defaultProfitPercent = 7.00): array
    {
        if ($rawVariants === []) {
            return [];
        }

        $allowedSizes = ['32', '34', '36', '38', '40', '42', '44', '46', '48', '50', '52', '54', '56', '58', '60', 'Default'];
        $allowedColours = ['Black', 'White', 'Red', 'Blue', 'Green', 'Yellow', 'Pink', 'Purple', 'Orange', 'Brown', 'Grey', 'Maroon', 'Default'];

        $seen = [];
        $result = [];
        foreach ($rawVariants as $idx => $raw) {
            $v = Validator::validate((array) $raw, [
                'size' => 'required|string|min:1|max:30',
                'colour' => 'required|string|min:1|max:60',
                'colour_hex' => 'nullable|string|max:16',
                'cost_price' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
                'profit_percent' => 'nullable|decimal:2|min_value:0|max_value:1000',
                'selling_price' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
                'is_selling_price_overridden' => 'nullable|boolean',
                'mrp' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
                'opening_stock' => 'nullable|integer|min_value:0|max_value:1000000',
                'min_stock_level' => 'nullable|integer|min_value:0|max_value:1000000',
                'is_active' => 'nullable|boolean',
            ]);

            $size = trim((string) $v['size']);
            $colour = trim((string) $v['colour']);
            if (!in_array($size, $allowedSizes, true)) {
                throw new ValidationException([
                    "variants.{$idx}.size" => ["Invalid clothing size '{$size}'. Allowed sizes: 32 to 60."],
                ]);
            }
            if (!in_array($colour, $allowedColours, true)) {
                throw new ValidationException([
                    "variants.{$idx}.colour" => ["Invalid clothing colour '{$colour}'."],
                ]);
            }
            $key = strtolower($size) . '||' . strtolower($colour);
            if (isset($seen[$key])) {
                throw new ValidationException([
                    "variants.{$idx}" => ["Duplicate size and colour combination: {$size} / {$colour}."],
                ]);
            }
            $seen[$key] = true;

            $slugColour = strtoupper((string) preg_replace('/[^a-zA-Z0-9]+/', '', $colour));
            $slugSize = strtoupper((string) preg_replace('/[^a-zA-Z0-9]+/', '', $size));
            $variantSku = substr("{$baseSku}-{$slugSize}-{$slugColour}", 0, 96);

            $vCost = isset($v['cost_price']) && $v['cost_price'] !== ''
                ? number_format((float) $v['cost_price'], 2, '.', '')
                : null;
            $vProfitVal = isset($v['profit_percent']) && $v['profit_percent'] !== ''
                ? (float) $v['profit_percent']
                : null;
            $vProfit = $vProfitVal !== null ? number_format($vProfitVal, 2, '.', '') : null;
            $vOverridden = !empty($v['is_selling_price_overridden']);
            $vSell = isset($v['selling_price']) && $v['selling_price'] !== ''
                ? number_format((float) $v['selling_price'], 2, '.', '')
                : null;

            if ($vCost !== null && !$vOverridden) {
                $effectiveMarkup = $vProfitVal ?? $defaultProfitPercent;
                $vSell = self::calculateSellingPrice((float) $vCost, $effectiveMarkup);
            }

            $result[] = [
                'size' => $size,
                'colour' => $colour,
                'colour_hex' => $v['colour_hex'] ?? null,
                'variant_sku' => $variantSku,
                'cost_price' => $vCost,
                'profit_percent' => $vProfit,
                'selling_price' => $vSell,
                'is_selling_price_overridden' => $vOverridden,
                'mrp' => isset($v['mrp']) && $v['mrp'] !== '' ? number_format((float) $v['mrp'], 2, '.', '') : null,
                'opening_stock' => (string) (int) ($v['opening_stock'] ?? 0),
                'min_stock_level' => (string) (int) ($v['min_stock_level'] ?? $defaultMinStock),
                'is_active' => array_key_exists('is_active', $v) ? (bool) $v['is_active'] : true,
            ];
        }

        return $result;
    }

    /**
     * Resolve product-level Price Jumping settings and apply size-step selling prices
     * to non-manually-overridden variants.
     *
     * @param list<array<string, mixed>> $normalizedVariants
     * @return array{0: bool, 1: ?string, 2: ?string, 3: list<array<string, mixed>>}
     */
    private function applyPriceJumpingToVariants(
        array $data,
        array $normalizedVariants,
        string $fallbackSellingPrice,
        ?array $existing = null
    ): array {
        $enabled = array_key_exists('price_jump_enabled', $data)
            ? (bool) $data['price_jump_enabled']
            : (bool) ($existing['price_jump_enabled'] ?? false);

        $baseRaw = array_key_exists('price_jump_base_price', $data)
            ? $data['price_jump_base_price']
            : ($existing['price_jump_base_price'] ?? null);
        $stepRaw = array_key_exists('price_jump_step', $data)
            ? $data['price_jump_step']
            : ($existing['price_jump_step'] ?? null);

        if (!$enabled) {
            $baseStr = $baseRaw !== null && $baseRaw !== '' ? number_format((float) $baseRaw, 2, '.', '') : null;
            $stepStr = $stepRaw !== null && $stepRaw !== '' ? number_format((float) $stepRaw, 2, '.', '') : null;
            foreach ($normalizedVariants as &$v) {
                if (empty($v['is_selling_price_overridden']) && ($v['cost_price'] === null || $v['cost_price'] === '')) {
                    $v['selling_price'] = null;
                }
            }
            unset($v);
            return [false, $baseStr, $stepStr, $normalizedVariants];
        }

        $baseFloat = ($baseRaw !== null && $baseRaw !== '') ? (float) $baseRaw : (float) $fallbackSellingPrice;
        $stepFloat = ($stepRaw !== null && $stepRaw !== '') ? (float) $stepRaw : 40.00;
        if ($baseFloat < 0 || $stepFloat < 0) {
            throw new ValidationException([
                'price_jump_base_price' => ['Price jumping base price and step increment must be 0 or greater.'],
            ]);
        }

        $baseStr = number_format($baseFloat, 2, '.', '');
        $stepStr = number_format($stepFloat, 2, '.', '');
        $basePaise = (int) round($baseFloat * 100);
        $stepPaise = (int) round($stepFloat * 100);

        $uniqueSizes = [];
        foreach ($normalizedVariants as $v) {
            $sz = (string) $v['size'];
            if ($sz !== 'Default' && !in_array($sz, $uniqueSizes, true)) {
                $uniqueSizes[] = $sz;
            }
        }
        usort($uniqueSizes, static function (string $a, string $b): int {
            if (is_numeric($a) && is_numeric($b)) {
                return (float) $a <=> (float) $b;
            }
            return strnatcasecmp($a, $b);
        });
        $sizeStepIndex = array_flip($uniqueSizes);
        $lowestSizeNum = ($uniqueSizes !== [] && is_numeric($uniqueSizes[0])) ? (float) $uniqueSizes[0] : null;

        foreach ($normalizedVariants as &$v) {
            if (!empty($v['is_selling_price_overridden'])) {
                continue;
            }
            $sz = (string) $v['size'];
            if (!isset($sizeStepIndex[$sz])) {
                continue;
            }
            if ($lowestSizeNum !== null && is_numeric($sz)) {
                $steps = max(0, (int) round(((float) $sz - $lowestSizeNum) / 2));
            } else {
                $steps = (int) $sizeStepIndex[$sz];
            }
            $computedPaise = $basePaise + ($steps * $stepPaise);
            $v['selling_price'] = number_format($computedPaise / 100, 2, '.', '');
        }
        unset($v);

        return [true, $baseStr, $stepStr, $normalizedVariants];
    }

    public function duplicate(int $id, array $options, ?string $actor = null): array
    {
        $source = $this->products->findById($id);
        if ($source === null) {
            throw new NotFoundException('Source product not found.');
        }

        $newName = trim((string) ($options['name'] ?? ''));
        if ($newName === '') {
            $newName = $source['name'] . ' (Copy)';
        }
        $newSku = trim((string) ($options['sku'] ?? ''));
        if ($newSku === '') {
            $newSku = $this->products->generateNextSku();
        }

        $copyVariants = array_key_exists('copy_variants', $options) ? (bool) $options['copy_variants'] : true;
        $copyOpeningStock = !empty($options['copy_opening_stock']);

        $variantsPayload = [];
        if ($copyVariants) {
            $srcVariants = $this->variants->findByProductId($id);
            foreach ($srcVariants as $sv) {
                $variantsPayload[] = [
                    'size' => $sv['size'],
                    'colour' => $sv['colour'],
                    'colour_hex' => $sv['colour_hex'],
                    'cost_price' => $sv['cost_price'],
                    'profit_percent' => $sv['profit_percent'],
                    'selling_price' => $sv['selling_price'],
                    'is_selling_price_overridden' => (bool) ($sv['is_selling_price_overridden'] ?? false),
                    'mrp' => $sv['mrp'],
                    'opening_stock' => $copyOpeningStock ? (int) $sv['current_stock'] : 0,
                    'min_stock_level' => (int) $sv['min_stock_level'],
                    'is_active' => (bool) $sv['is_active'],
                ];
            }
        }

        return $this->create([
            'category_id' => (int) $source['category_id'],
            'unit_id' => (int) $source['unit_id'],
            'sku' => $newSku,
            'barcode' => null,
            'name' => $newName,
            'description' => $source['description'],
            'hsn_code' => $source['hsn_code'],
            'cost_price' => $source['cost_price'],
            'profit_percent' => $source['profit_percent'] ?? '7.00',
            'selling_price' => $source['selling_price'],
            'is_selling_price_overridden' => (bool) ($source['is_selling_price_overridden'] ?? false),
            'price_jump_enabled' => (bool) ($source['price_jump_enabled'] ?? false),
            'price_jump_base_price' => $source['price_jump_base_price'] ?? null,
            'price_jump_step' => $source['price_jump_step'] ?? null,
            'mrp' => $source['mrp'],
            'gst_rate' => $source['gst_rate'],
            'is_tax_inclusive' => (bool) $source['is_tax_inclusive'],
            'tax_type' => $source['tax_type'],
            'min_stock_level' => (int) $source['min_stock_level'],
            'opening_stock' => ($copyOpeningStock && !$copyVariants) ? (int) $source['current_stock'] : 0,
            'is_active' => true,
            'variants' => $variantsPayload,
        ], $actor);
    }

    public function setStatus(int $id, bool $isActive): array
    {
        $existing = $this->products->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Product not found.');
        }

        $this->products->updateStatus($id, $isActive);
        return $this->getDetail($id);
    }

    /**
     * Permanently delete a product only when it has no historical transaction references.
     *
     * @return array{id: int, name: string, sku: string, deleted: bool}
     */
    public function deleteProduct(int $id): array
    {
        $imageToRemove = null;
        $docsToRemove = [];

        $deletedInfo = Database::transaction(function (PDO $pdo) use ($id, &$imageToRemove, &$docsToRemove): array {
            $existing = $this->products->findByIdForUpdate($id);
            if ($existing === null) {
                throw new NotFoundException('Product not found.');
            }

            $checks = [
                'invoices' => 'SELECT COUNT(*) FROM invoice_items WHERE product_id = :id',
                'purchases' => 'SELECT COUNT(*) FROM purchase_items WHERE product_id = :id',
                'sales returns' => 'SELECT COUNT(*) FROM sales_return_items WHERE product_id = :id',
                'purchase returns' => 'SELECT COUNT(*) FROM purchase_return_items WHERE product_id = :id',
                'inventory adjustments' => 'SELECT COUNT(*) FROM stock_adjustment_items WHERE product_id = :id',
                'inventory movements' => "SELECT COUNT(*) FROM stock_movements WHERE product_id = :id AND movement_type != 'opening'",
            ];

            $foundRefs = [];
            foreach ($checks as $label => $sql) {
                $stmt = $pdo->prepare($sql);
                $stmt->execute(['id' => $id]);
                if ((int) $stmt->fetchColumn() > 0) {
                    $foundRefs[] = $label;
                }
            }

            if ($foundRefs !== []) {
                throw new ConflictException(
                    sprintf(
                        'Cannot permanently delete "%s" because it has historical transactions (%s). Please disable the product instead to preserve financial and stock history.',
                        (string) $existing['name'],
                        implode(', ', $foundRefs)
                    )
                );
            }

            $imageToRemove = $existing['image_path'] ?? null;
            $docsToRemove = $this->documents->findByProductId($id);

            foreach ([
                'DELETE FROM stock_movements WHERE product_id = :id',
                'DELETE FROM product_price_history WHERE product_id = :id',
                'DELETE FROM product_documents WHERE product_id = :id',
                'DELETE FROM product_variants WHERE product_id = :id',
                'DELETE FROM products WHERE id = :id',
            ] as $delSql) {
                $stmt = $pdo->prepare($delSql);
                $stmt->execute(['id' => $id]);
            }

            return [
                'id' => $id,
                'name' => (string) $existing['name'],
                'sku' => (string) $existing['sku'],
                'deleted' => true,
            ];
        });

        // Clean up local image and document files after commit
        $this->removeImageFileIfUnreferenced($imageToRemove, $id);
        $docsDir = realpath(self::getProductDocumentsDirectory());
        if ($docsDir !== false) {
            foreach ($docsToRemove as $doc) {
                $stored = (string) ($doc['stored_filename'] ?? '');
                $safeName = basename($stored);
                if ($safeName === '' || $safeName !== $stored || str_contains($safeName, '..')) {
                    continue;
                }
                $fullPath = realpath($docsDir . DIRECTORY_SEPARATOR . $safeName);
                if ($fullPath !== false && is_file($fullPath) && str_starts_with($fullPath, $docsDir . DIRECTORY_SEPARATOR)) {
                    @unlink($fullPath);
                }
            }
        }

        return $deletedInfo;
    }

    public static function getProductImagesDirectory(): string
    {
        return SettingsRepository::getAssetsDirectory() . DIRECTORY_SEPARATOR . 'products';
    }

    public static function getProductDocumentsDirectory(): string
    {
        return SettingsRepository::getAssetsDirectory() . DIRECTORY_SEPARATOR . 'documents';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listDocuments(int $productId): array
    {
        if ($this->products->findById($productId) === null) {
            throw new NotFoundException('Product not found.');
        }
        return $this->documents->findByProductId($productId);
    }

    /**
     * @return array<string, mixed>
     */
    public function uploadDocument(
        int $productId,
        string $tmpPath,
        string $originalName,
        int $size,
        string $category = 'Other',
        ?string $displayName = null,
        bool $isUploadedFile = true
    ): array {
        if ($this->products->findById($productId) === null) {
            throw new NotFoundException('Product not found.');
        }

        $safeCategory = in_array($category, self::ALLOWED_DOCUMENT_CATEGORIES, true) ? $category : 'Other';
        $stored = $this->validateAndStoreDocumentFile($productId, $tmpPath, $originalName, $size, $isUploadedFile);

        $label = trim((string) ($displayName ?? ''));
        if ($label === '') {
            $label = $stored['clean_original_name'];
        }
        $label = mb_substr($label, 0, 180);

        $docId = $this->documents->create([
            'product_id' => $productId,
            'display_name' => $label,
            'original_filename' => $stored['clean_original_name'],
            'stored_filename' => $stored['stored_filename'],
            'category' => $safeCategory,
            'mime_type' => $stored['mime'],
            'file_size' => $size,
        ]);

        return $this->documents->findById($docId) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateDocumentMeta(int $productId, int $docId, string $displayName, string $category): array
    {
        $doc = $this->documents->findById($docId);
        if ($doc === null || (int) $doc['product_id'] !== $productId) {
            throw new NotFoundException('Product document not found.');
        }

        $cleanName = trim($displayName);
        if ($cleanName === '') {
            throw new ValidationException(['display_name' => ['Document label is required.']]);
        }
        $safeCategory = in_array($category, self::ALLOWED_DOCUMENT_CATEGORIES, true) ? $category : 'Other';

        $this->documents->updateMeta($docId, mb_substr($cleanName, 0, 180), $safeCategory);
        return $this->documents->findById($docId) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    public function replaceDocument(
        int $productId,
        int $docId,
        string $tmpPath,
        string $originalName,
        int $size,
        bool $isUploadedFile = true
    ): array {
        $doc = $this->documents->findById($docId);
        if ($doc === null || (int) $doc['product_id'] !== $productId) {
            throw new NotFoundException('Product document not found.');
        }

        $stored = $this->validateAndStoreDocumentFile($productId, $tmpPath, $originalName, $size, $isUploadedFile);
        $oldStored = (string) ($doc['stored_filename'] ?? '');

        $this->documents->replaceFile($docId, [
            'original_filename' => $stored['clean_original_name'],
            'stored_filename' => $stored['stored_filename'],
            'mime_type' => $stored['mime'],
            'file_size' => $size,
        ]);

        $this->removeDocumentFile($oldStored);
        return $this->documents->findById($docId) ?? [];
    }

    /**
     * @return array{path: string, mime: string, filename: string}
     */
    public function resolveDocumentFilePath(int $productId, int $docId): array
    {
        $doc = $this->documents->findById($docId);
        if ($doc === null || (int) $doc['product_id'] !== $productId) {
            throw new NotFoundException('Product document not found.');
        }

        $storedName = (string) ($doc['stored_filename'] ?? '');
        $safeName = basename($storedName);
        if ($safeName === '' || $safeName !== $storedName || str_contains($safeName, '..')) {
            throw new NotFoundException('Product document file not found.');
        }

        $dir = realpath(self::getProductDocumentsDirectory());
        if ($dir === false) {
            throw new NotFoundException('Product document file not found.');
        }

        $fullPath = realpath($dir . DIRECTORY_SEPARATOR . $safeName);
        if ($fullPath === false || !is_file($fullPath) || !str_starts_with($fullPath, $dir . DIRECTORY_SEPARATOR)) {
            throw new NotFoundException('Product document file not found on disk.');
        }

        return [
            'path' => $fullPath,
            'mime' => (string) ($doc['mime_type'] ?: 'application/octet-stream'),
            'filename' => (string) ($doc['original_filename'] ?: $safeName),
        ];
    }

    public function deleteDocument(int $productId, int $docId): void
    {
        $doc = $this->documents->findById($docId);
        if ($doc === null || (int) $doc['product_id'] !== $productId) {
            throw new NotFoundException('Product document not found.');
        }

        $this->documents->delete($docId);
        $this->removeDocumentFile((string) ($doc['stored_filename'] ?? ''));
    }

    /**
     * @return array{stored_filename: string, clean_original_name: string, mime: string}
     */
    private function validateAndStoreDocumentFile(
        int $productId,
        string $tmpPath,
        string $originalName,
        int $size,
        bool $isUploadedFile
    ): array {
        if ($size <= 0) {
            throw new ValidationException(['document' => ['Uploaded document file is empty.']]);
        }
        if ($size > 10 * 1024 * 1024) {
            throw new ValidationException(['document' => ['Product document must not exceed 10 MB.']]);
        }
        if (!is_file($tmpPath)) {
            throw new BadRequestException('Uploaded document temporary file is missing.');
        }

        $cleanOriginal = basename(str_replace('\\', '/', trim($originalName)));
        if ($cleanOriginal === '' || $cleanOriginal === '.' || $cleanOriginal === '..') {
            $cleanOriginal = 'document';
        }
        $cleanOriginal = mb_substr($cleanOriginal, 0, 255);
        $ext = strtolower(pathinfo($cleanOriginal, PATHINFO_EXTENSION));

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string) ($finfo->file($tmpPath) ?: '');

        $allowedMimeMap = [
            'application/pdf' => ['pdf'],
            'image/jpeg' => ['jpg', 'jpeg'],
            'image/png' => ['png'],
            'application/msword' => ['doc'],
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
            'application/vnd.ms-office' => ['doc'],
        ];

        $resolvedExt = null;
        if (isset($allowedMimeMap[$mime])) {
            $resolvedExt = in_array($ext, $allowedMimeMap[$mime], true) ? $ext : $allowedMimeMap[$mime][0];
        } elseif ($mime === 'application/zip' && $ext === 'docx') {
            // Verify ZIP contains word/document.xml for genuine DOCX
            $isDocx = false;
            if (class_exists(\ZipArchive::class)) {
                $zip = new \ZipArchive();
                if ($zip->open($tmpPath) === true) {
                    $isDocx = $zip->locateName('word/document.xml') !== false;
                    $zip->close();
                }
            }
            if ($isDocx) {
                $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
                $resolvedExt = 'docx';
            }
        }

        if ($resolvedExt === null) {
            throw new ValidationException([
                'document' => ['Only PDF, JPG, JPEG, PNG, DOC, and DOCX files are allowed.'],
            ]);
        }

        $dir = self::getProductDocumentsDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BadRequestException('Unable to create product documents directory.');
        }
        $realDir = realpath($dir);
        if ($realDir === false) {
            throw new BadRequestException('Invalid product documents directory.');
        }

        $storedFilename = sprintf(
            'doc_%d_%s_%s.%s',
            $productId,
            gmdate('YmdHis'),
            bin2hex(random_bytes(4)),
            $resolvedExt
        );
        $targetPath = $realDir . DIRECTORY_SEPARATOR . $storedFilename;

        $moved = $isUploadedFile
            ? move_uploaded_file($tmpPath, $targetPath)
            : copy($tmpPath, $targetPath);
        if (!$moved) {
            throw new BadRequestException('Unable to save uploaded product document.');
        }

        return [
            'stored_filename' => $storedFilename,
            'clean_original_name' => $cleanOriginal,
            'mime' => $mime,
        ];
    }

    private function removeDocumentFile(string $storedFilename): void
    {
        $safeName = basename($storedFilename);
        if ($safeName === '' || $safeName !== $storedFilename || str_contains($safeName, '..')) {
            return;
        }
        $dir = realpath(self::getProductDocumentsDirectory());
        if ($dir === false) {
            return;
        }
        $fullPath = realpath($dir . DIRECTORY_SEPARATOR . $safeName);
        if ($fullPath !== false && is_file($fullPath) && str_starts_with($fullPath, $dir . DIRECTORY_SEPARATOR)) {
            @unlink($fullPath);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function uploadImage(int $id, string $tmpPath, int $size, bool $isUploadedFile = true): array
    {
        $existing = $this->products->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Product not found.');
        }

        if ($size <= 0) {
            throw new ValidationException(['image' => ['Uploaded image file is empty.']]);
        }
        if ($size > 5 * 1024 * 1024) {
            throw new ValidationException(['image' => ['Product image must not exceed 5 MB.']]);
        }

        if (!is_file($tmpPath)) {
            throw new BadRequestException('Uploaded image temporary file is missing.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmpPath);
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($extMap[$mime])) {
            throw new ValidationException(['image' => ['Only JPG, JPEG, PNG, and WebP images are allowed.']]);
        }

        if (@getimagesize($tmpPath) === false) {
            throw new ValidationException(['image' => ['Uploaded file is not a valid image.']]);
        }

        $dir = self::getProductImagesDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BadRequestException('Unable to create product images directory.');
        }
        $realDir = realpath($dir);
        if ($realDir === false) {
            throw new BadRequestException('Invalid product images directory.');
        }

        $filename = sprintf('prod_%d_%s_%s.%s', $id, gmdate('YmdHis'), bin2hex(random_bytes(4)), $extMap[$mime]);
        $targetPath = $realDir . DIRECTORY_SEPARATOR . $filename;

        $moved = $isUploadedFile
            ? move_uploaded_file($tmpPath, $targetPath)
            : copy($tmpPath, $targetPath);
        if (!$moved) {
            throw new BadRequestException('Unable to save uploaded product image.');
        }

        $oldImage = $existing['image_path'] ?? null;
        $this->products->updateImagePath($id, $filename);
        $this->removeImageFileIfUnreferenced($oldImage, $id);

        return $this->getDetail($id);
    }

    /**
     * @return array{path: string, mime: string}
     */
    public function resolveImageFilePath(int $id): array
    {
        $existing = $this->products->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Product not found.');
        }

        $imageName = $existing['image_path'] ?? null;
        if (!is_string($imageName) || trim($imageName) === '') {
            throw new NotFoundException('Product image not found.');
        }

        $safeName = basename($imageName);
        if ($safeName !== $imageName || str_contains($safeName, '..')) {
            throw new NotFoundException('Product image not found.');
        }

        $dir = realpath(self::getProductImagesDirectory());
        if ($dir === false) {
            throw new NotFoundException('Product image not found.');
        }

        $fullPath = realpath($dir . DIRECTORY_SEPARATOR . $safeName);
        if ($fullPath === false || !is_file($fullPath) || !str_starts_with($fullPath, $dir . DIRECTORY_SEPARATOR)) {
            throw new NotFoundException('Product image not found.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($fullPath) ?: 'image/jpeg';

        return [
            'path' => $fullPath,
            'mime' => $mime,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteImage(int $id): array
    {
        $existing = $this->products->findById($id);
        if ($existing === null) {
            throw new NotFoundException('Product not found.');
        }

        $oldImage = $existing['image_path'] ?? null;
        $this->products->updateImagePath($id, null);
        $this->removeImageFileIfUnreferenced($oldImage, $id);

        return $this->getDetail($id);
    }

    private function removeImageFileIfUnreferenced(?string $imageName, int $excludeProductId): void
    {
        if (!is_string($imageName) || trim($imageName) === '') {
            return;
        }
        $safeName = basename($imageName);
        if ($safeName !== $imageName || str_contains($safeName, '..')) {
            return;
        }
        if ($this->products->countByImagePath($safeName, $excludeProductId) > 0) {
            return;
        }
        $dir = realpath(self::getProductImagesDirectory());
        if ($dir === false) {
            return;
        }
        $fullPath = realpath($dir . DIRECTORY_SEPARATOR . $safeName);
        if ($fullPath !== false && is_file($fullPath) && str_starts_with($fullPath, $dir . DIRECTORY_SEPARATOR)) {
            @unlink($fullPath);
        }
    }

    private function assertReferencesAndUniqueness(array &$data, ?int $excludeId = null): void
    {
        if ($this->categories->findById((int) $data['category_id']) === null) {
            throw new ValidationException(['category_id' => ['Selected category does not exist.']]);
        }

        $pcsUnit = $this->units->findPiecesUnit();
        if ($pcsUnit === null) {
            $pcsId = $this->units->create([
                'name' => 'Pieces',
                'short_name' => 'pcs',
                'allow_decimal' => false,
                'is_active' => true,
            ]);
            $pcsUnit = ['id' => $pcsId];
        }
        $pcsUnitId = (int) $pcsUnit['id'];
        if (isset($data['unit_id']) && $data['unit_id'] !== '' && $data['unit_id'] !== null) {
            if ((int) $data['unit_id'] !== $pcsUnitId) {
                throw new ValidationException(['unit_id' => ['Only Pieces (pcs) is supported as the product unit.']]);
            }
        }
        $data['unit_id'] = $pcsUnitId;

        if ($this->products->existsBySku($data['sku'], $excludeId)) {
            throw new ConflictException('A product with this SKU already exists.', [
                'sku' => ['SKU must be unique.'],
            ]);
        }

        if (!empty($data['barcode']) && $this->products->existsByBarcode($data['barcode'], $excludeId)) {
            throw new ConflictException('A product with this barcode already exists.', [
                'barcode' => ['Barcode must be unique.'],
            ]);
        }
    }
}
