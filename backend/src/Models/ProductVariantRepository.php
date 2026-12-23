<?php

declare(strict_types=1);

namespace App\Models;

final class ProductVariantRepository extends BaseRepository
{
    public function findByProductId(int $productId): array
    {
        return $this->fetchAll(
            'SELECT id, product_id, size, colour, colour_hex, variant_sku, barcode, cost_price, profit_percent, selling_price, is_selling_price_overridden, mrp, current_stock, min_stock_level, is_active, created_at, updated_at
             FROM product_variants
             WHERE product_id = :product_id
             ORDER BY (size = \'Default\') DESC, size ASC, colour ASC',
            ['product_id' => $productId]
        );
    }

    /**
     * @param list<int> $productIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function findByProductIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $rows = $this->fetchAll(
            "SELECT id, product_id, size, colour, colour_hex, variant_sku, barcode, cost_price, profit_percent, selling_price, is_selling_price_overridden, mrp, current_stock, min_stock_level, is_active
             FROM product_variants
             WHERE product_id IN ({$placeholders})
             ORDER BY (size = 'Default') DESC, size ASC, colour ASC",
            array_values($productIds)
        );

        $grouped = [];
        foreach ($rows as $row) {
            $pid = (int) $row['product_id'];
            $grouped[$pid][] = $row;
        }
        return $grouped;
    }

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT pv.*, p.name AS product_name, p.sku AS product_sku,
                    COALESCE(pv.cost_price, p.cost_price) AS cost_price,
                    COALESCE(pv.selling_price, p.selling_price) AS selling_price,
                    COALESCE(pv.mrp, p.mrp) AS mrp,
                    p.is_active AS product_is_active
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             WHERE pv.id = :id',
            ['id' => $id]
        );
    }

    public function findByIdForUpdate(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT id, product_id, size, colour, variant_sku, current_stock, min_stock_level, is_active
             FROM product_variants
             WHERE id = :id
             FOR UPDATE',
            ['id' => $id]
        );
    }

    public function findDefaultForProductForUpdate(int $productId): ?array
    {
        return $this->fetchOne(
            "SELECT id, product_id, size, colour, variant_sku, current_stock, min_stock_level, is_active
             FROM product_variants
             WHERE product_id = :product_id
             ORDER BY (size = 'Default' AND colour = 'Default') DESC, is_active DESC, id ASC
             LIMIT 1
             FOR UPDATE",
            ['product_id' => $productId]
        );
    }

    public function findByCombo(int $productId, string $size, string $colour): ?array
    {
        return $this->fetchOne(
            'SELECT id, product_id, size, colour, colour_hex, variant_sku, cost_price, profit_percent, selling_price, is_selling_price_overridden, mrp, current_stock, min_stock_level, is_active
             FROM product_variants
             WHERE product_id = :product_id AND LOWER(size) = LOWER(:size) AND LOWER(colour) = LOWER(:colour)
             LIMIT 1',
            ['product_id' => $productId, 'size' => $size, 'colour' => $colour]
        );
    }

    public function findByBarcode(string $barcode): ?array
    {
        return $this->fetchOne(
            'SELECT
                pv.id AS variant_id,
                pv.product_id,
                p.name AS product_name,
                p.sku,
                p.image_path,
                pv.barcode,
                pv.variant_sku,
                pv.size,
                pv.colour,
                pv.colour_hex,
                pv.current_stock,
                pv.min_stock_level,
                pv.is_active,
                p.is_active AS product_is_active,
                COALESCE(pv.mrp, p.mrp) AS mrp,
                COALESCE(pv.selling_price, p.selling_price) AS selling_price,
                p.gst_rate,
                p.tax_type,
                p.is_tax_inclusive,
                u.short_name AS unit_short_name
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             INNER JOIN units u ON u.id = p.unit_id
             WHERE pv.barcode = :barcode
             LIMIT 1',
            ['barcode' => $barcode]
        );
    }

    public function allocateNextBarcode(): string
    {
        $pdo = $this->db();
        $row = $this->fetchOne('SELECT next_val FROM barcode_sequences WHERE id = 1 FOR UPDATE');
        if ($row === null) {
            $pdo->exec('INSERT IGNORE INTO barcode_sequences (id, next_val) VALUES (1, 1)');
            $row = $this->fetchOne('SELECT next_val FROM barcode_sequences WHERE id = 1 FOR UPDATE');
        }
        $nextVal = max(1, (int) ($row['next_val'] ?? 1));
        $code = sprintf('BC%06d', $nextVal);
        $this->execute('UPDATE barcode_sequences SET next_val = :nv WHERE id = 1', ['nv' => $nextVal + 1]);
        return $code;
    }

    public function create(array $data): int
    {
        $barcode = !empty($data['barcode']) ? trim((string) $data['barcode']) : $this->allocateNextBarcode();
        $this->execute(
            'INSERT INTO product_variants (
                product_id, size, colour, colour_hex, variant_sku, barcode, cost_price, profit_percent, selling_price, is_selling_price_overridden, mrp, current_stock, min_stock_level, is_active
             ) VALUES (
                :product_id, :size, :colour, :colour_hex, :variant_sku, :barcode, :cost_price, :profit_percent, :selling_price, :is_selling_price_overridden, :mrp, :current_stock, :min_stock_level, :is_active
             )',
            [
                'product_id' => $data['product_id'],
                'size' => $data['size'],
                'colour' => $data['colour'],
                'colour_hex' => $data['colour_hex'] ?? null,
                'variant_sku' => $data['variant_sku'] ?? null,
                'barcode' => $barcode,
                'cost_price' => $data['cost_price'] ?? null,
                'profit_percent' => $data['profit_percent'] ?? null,
                'selling_price' => $data['selling_price'] ?? null,
                'is_selling_price_overridden' => !empty($data['is_selling_price_overridden']) ? 1 : 0,
                'mrp' => $data['mrp'] ?? null,
                'current_stock' => $data['current_stock'] ?? '0',
                'min_stock_level' => $data['min_stock_level'] ?? '0',
                'is_active' => array_key_exists('is_active', $data) ? ($data['is_active'] ? 1 : 0) : 1,
            ]
        );

        return (int) $this->db()->lastInsertId();
    }

    public function updateVariantMeta(int $id, array $data): void
    {
        $this->execute(
            'UPDATE product_variants
             SET colour_hex = :colour_hex,
                 cost_price = :cost_price,
                 profit_percent = :profit_percent,
                 selling_price = :selling_price,
                 is_selling_price_overridden = :is_selling_price_overridden,
                 mrp = :mrp,
                 min_stock_level = :min_stock_level,
                 is_active = :is_active
             WHERE id = :id',
            [
                'id' => $id,
                'colour_hex' => $data['colour_hex'] ?? null,
                'cost_price' => $data['cost_price'] ?? null,
                'profit_percent' => $data['profit_percent'] ?? null,
                'selling_price' => $data['selling_price'] ?? null,
                'is_selling_price_overridden' => !empty($data['is_selling_price_overridden']) ? 1 : 0,
                'mrp' => $data['mrp'] ?? null,
                'min_stock_level' => $data['min_stock_level'] ?? '0',
                'is_active' => ($data['is_active'] ?? true) ? 1 : 0,
            ]
        );
    }

    public function updateStock(int $variantId, string $newStock): void
    {
        $this->execute(
            'UPDATE product_variants SET current_stock = :current_stock WHERE id = :id',
            ['id' => $variantId, 'current_stock' => $newStock]
        );
    }

    public function updateMinStock(int $variantId, int $minStock): void
    {
        $this->execute(
            'UPDATE product_variants SET min_stock_level = :min_stock_level WHERE id = :id',
            ['id' => $variantId, 'min_stock_level' => (string) $minStock]
        );
    }

    public function syncProductTotalStock(int $productId): string
    {
        $row = $this->fetchOne(
            'SELECT COALESCE(SUM(current_stock), 0.000) AS total_stock
             FROM product_variants
             WHERE product_id = :product_id AND is_active = 1',
            ['product_id' => $productId]
        );
        $total = (string) (int) round((float) ($row['total_stock'] ?? 0));
        $this->execute(
            'UPDATE products SET current_stock = :current_stock WHERE id = :id',
            ['id' => $productId, 'current_stock' => $total]
        );
        return $total;
    }

    public function paginateVariants(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));
        $offset = ($page - 1) * $perPage;

        $where = ['p.is_active = 1'];
        $params = [];

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(p.name LIKE :s_name OR p.sku LIKE :s_sku OR pv.size LIKE :s_size OR pv.colour LIKE :s_colour OR pv.variant_sku LIKE :s_vsku)';
            $term = '%' . $search . '%';
            $params['s_name'] = $term;
            $params['s_sku'] = $term;
            $params['s_size'] = $term;
            $params['s_colour'] = $term;
            $params['s_vsku'] = $term;
        }
        if (!empty($filters['product_id'])) {
            $where[] = 'pv.product_id = :product_id';
            $params['product_id'] = (int) $filters['product_id'];
        }
        if (!empty($filters['size'])) {
            $where[] = 'pv.size = :size';
            $params['size'] = (string) $filters['size'];
        }
        if (!empty($filters['colour'])) {
            $where[] = 'pv.colour = :colour';
            $params['colour'] = (string) $filters['colour'];
        }
        $stockStatus = (string) ($filters['stock_status'] ?? '');
        if ($stockStatus === 'out_of_stock') {
            $where[] = 'pv.current_stock <= 0';
        } elseif ($stockStatus === 'low_stock') {
            $where[] = 'pv.current_stock > 0 AND pv.min_stock_level > 0 AND pv.current_stock <= pv.min_stock_level';
        } elseif ($stockStatus === 'in_stock') {
            $where[] = 'pv.current_stock > 0 AND (pv.min_stock_level = 0 OR pv.current_stock > pv.min_stock_level)';
        }

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $countRow = $this->fetchOne(
            "SELECT COUNT(*) AS cnt
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             {$whereSql}",
            $params
        );
        $total = (int) ($countRow['cnt'] ?? 0);

        $items = $this->fetchAll(
            "SELECT
                pv.id,
                pv.product_id,
                p.name AS product_name,
                p.sku AS product_sku,
                p.image_path,
                u.short_name AS unit_short_name,
                pv.size,
                pv.colour,
                pv.colour_hex,
                pv.variant_sku,
                pv.barcode,
                COALESCE(pv.cost_price, p.cost_price) AS cost_price,
                COALESCE(pv.selling_price, p.selling_price) AS selling_price,
                pv.current_stock,
                pv.min_stock_level,
                pv.is_active
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             INNER JOIN units u ON u.id = p.unit_id
             {$whereSql}
             ORDER BY p.name ASC, (pv.size = 'Default') DESC, pv.size ASC, pv.colour ASC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }
}
