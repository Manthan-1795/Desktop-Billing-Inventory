<?php

declare(strict_types=1);

namespace App\Models;

final class ProductRepository extends BaseRepository
{
    private const SORT_MAP = [
        'name' => 'p.name',
        'sku' => 'p.sku',
        'selling_price' => 'p.selling_price',
        'current_stock' => 'p.current_stock',
        'created_at' => 'p.created_at',
    ];

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}}
     */
    public function paginate(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(p.name LIKE :s_name OR p.sku LIKE :s_sku OR p.barcode LIKE :s_barcode)';
            $term = '%' . $filters['search'] . '%';
            $params['s_name'] = $term;
            $params['s_sku'] = $term;
            $params['s_barcode'] = $term;
        }

        if (!empty($filters['category_id'])) {
            $where[] = 'p.category_id = :category_id';
            $params['category_id'] = (int) $filters['category_id'];
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== null) {
            $where[] = 'p.is_active = :is_active';
            $params['is_active'] = (int) $filters['is_active'];
        }

        if (!empty($filters['stock_status'])) {
            if ($filters['stock_status'] === 'out_of_stock') {
                $where[] = 'p.current_stock <= 0';
            } elseif ($filters['stock_status'] === 'low_stock') {
                $where[] = 'p.min_stock_level > 0 AND p.current_stock > 0 AND p.current_stock <= p.min_stock_level';
            } elseif ($filters['stock_status'] === 'in_stock') {
                $where[] = 'p.current_stock > 0 AND (p.min_stock_level = 0 OR p.current_stock > p.min_stock_level)';
            }
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $countRow = $this->fetchOne(
            "SELECT COUNT(*) AS total FROM products p {$whereSql}",
            $params
        );
        $total = (int) ($countRow['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $sortCol = self::SORT_MAP[$filters['sort_by'] ?? 'name'] ?? 'p.name';
        $sortDir = strtoupper((string) ($filters['sort_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

        $items = $this->fetchAll(
            "SELECT
                p.id,
                p.category_id,
                c.name AS category_name,
                p.unit_id,
                u.name AS unit_name,
                u.short_name AS unit_short_name,
                u.allow_decimal,
                p.sku,
                p.barcode,
                p.name,
                p.description,
                p.hsn_code,
                p.image_path,
                p.cost_price,
                p.profit_percent,
                p.selling_price,
                p.is_selling_price_overridden,
                p.mrp,
                p.gst_rate,
                p.is_tax_inclusive,
                p.tax_type,
                p.min_stock_level,
                p.current_stock,
                p.is_active,
                p.created_at,
                p.updated_at
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id
             INNER JOIN units u ON u.id = p.unit_id
             {$whereSql}
             ORDER BY {$sortCol} {$sortDir}, p.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        if ($items !== []) {
            $productIds = array_map(static fn (array $row): int => (int) $row['id'], $items);
            $variantsByProduct = (new ProductVariantRepository())->findByProductIds($productIds);
            foreach ($items as &$item) {
                $item['variants'] = $variantsByProduct[(int) $item['id']] ?? [];
            }
            unset($item);
        }

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
            'financial_summary' => $this->getInventoryFinancialSummary(),
        ];
    }

    /**
     * @return array{total_pieces: int, total_cost_value: string, total_selling_value: string, expected_profit: string}
     */
    public function getInventoryFinancialSummary(): array
    {
        $row = $this->fetchOne(
            "SELECT
                COALESCE(SUM(CASE WHEN pv.current_stock > 0 THEN pv.current_stock ELSE 0 END), 0) AS total_pieces,
                ROUND(COALESCE(SUM(CASE WHEN pv.current_stock > 0 THEN pv.current_stock * COALESCE(pv.cost_price, p.cost_price) ELSE 0.00 END), 0.00), 2) AS total_cost_value,
                ROUND(COALESCE(SUM(CASE WHEN pv.current_stock > 0 THEN pv.current_stock * COALESCE(pv.selling_price, p.selling_price) ELSE 0.00 END), 0.00), 2) AS total_selling_value
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             WHERE p.is_active = 1
               AND pv.is_active = 1"
        );

        $cost = (float) ($row['total_cost_value'] ?? 0);
        $sell = (float) ($row['total_selling_value'] ?? 0);
        $profit = round($sell - $cost, 2);

        return [
            'total_pieces' => (int) ($row['total_pieces'] ?? 0),
            'total_cost_value' => number_format($cost, 2, '.', ''),
            'total_selling_value' => number_format($sell, 2, '.', ''),
            'expected_profit' => number_format($profit, 2, '.', ''),
        ];
    }

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT
                p.*,
                c.name AS category_name,
                u.name AS unit_name,
                u.short_name AS unit_short_name,
                u.allow_decimal
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id
             INNER JOIN units u ON u.id = p.unit_id
             WHERE p.id = :id",
            ['id' => $id]
        );
    }

    public function findByIdForUpdate(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT id, name, sku, image_path, cost_price, current_stock, min_stock_level, is_active FROM products WHERE id = :id FOR UPDATE',
            ['id' => $id]
        );
    }

    public function existsBySku(string $sku, ?int $excludeId = null): bool
    {
        $sql = $excludeId !== null
            ? 'SELECT id FROM products WHERE LOWER(sku) = LOWER(:sku) AND id != :id LIMIT 1'
            : 'SELECT id FROM products WHERE LOWER(sku) = LOWER(:sku) LIMIT 1';
        $params = $excludeId !== null ? ['sku' => $sku, 'id' => $excludeId] : ['sku' => $sku];
        return $this->fetchOne($sql, $params) !== null;
    }

    public function existsByBarcode(string $barcode, ?int $excludeId = null): bool
    {
        $sql = $excludeId !== null
            ? 'SELECT id FROM products WHERE barcode = :barcode AND id != :id LIMIT 1'
            : 'SELECT id FROM products WHERE barcode = :barcode LIMIT 1';
        $params = $excludeId !== null ? ['barcode' => $barcode, 'id' => $excludeId] : ['barcode' => $barcode];
        return $this->fetchOne($sql, $params) !== null;
    }

    public function insert(array $data): int
    {
        $this->execute(
            'INSERT INTO products (
                category_id, unit_id, sku, barcode, name, description, hsn_code,
                cost_price, profit_percent, selling_price, is_selling_price_overridden,
                price_jump_enabled, price_jump_base_price, price_jump_step,
                mrp, gst_rate, is_tax_inclusive, tax_type,
                min_stock_level, current_stock, is_active
            ) VALUES (
                :category_id, :unit_id, :sku, :barcode, :name, :description, :hsn_code,
                :cost_price, :profit_percent, :selling_price, :is_selling_price_overridden,
                :price_jump_enabled, :price_jump_base_price, :price_jump_step,
                :mrp, :gst_rate, :is_tax_inclusive, :tax_type,
                :min_stock_level, :current_stock, :is_active
            )',
            [
                'category_id' => $data['category_id'],
                'unit_id' => $data['unit_id'],
                'sku' => $data['sku'],
                'barcode' => $data['barcode'],
                'name' => $data['name'],
                'description' => $data['description'],
                'hsn_code' => $data['hsn_code'],
                'cost_price' => $data['cost_price'],
                'profit_percent' => $data['profit_percent'] ?? '7.00',
                'selling_price' => $data['selling_price'],
                'is_selling_price_overridden' => !empty($data['is_selling_price_overridden']) ? 1 : 0,
                'price_jump_enabled' => !empty($data['price_jump_enabled']) ? 1 : 0,
                'price_jump_base_price' => $data['price_jump_base_price'] ?? null,
                'price_jump_step' => $data['price_jump_step'] ?? null,
                'mrp' => $data['mrp'],
                'gst_rate' => $data['gst_rate'],
                'is_tax_inclusive' => $data['is_tax_inclusive'] ? 1 : 0,
                'tax_type' => $data['tax_type'],
                'min_stock_level' => $data['min_stock_level'],
                'current_stock' => $data['current_stock'],
                'is_active' => $data['is_active'] ? 1 : 0,
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $this->execute(
            'UPDATE products SET
                category_id = :category_id,
                unit_id = :unit_id,
                sku = :sku,
                barcode = :barcode,
                name = :name,
                description = :description,
                hsn_code = :hsn_code,
                cost_price = :cost_price,
                profit_percent = :profit_percent,
                selling_price = :selling_price,
                is_selling_price_overridden = :is_selling_price_overridden,
                price_jump_enabled = :price_jump_enabled,
                price_jump_base_price = :price_jump_base_price,
                price_jump_step = :price_jump_step,
                mrp = :mrp,
                gst_rate = :gst_rate,
                is_tax_inclusive = :is_tax_inclusive,
                tax_type = :tax_type,
                min_stock_level = :min_stock_level,
                is_active = :is_active
             WHERE id = :id',
            [
                'id' => $id,
                'category_id' => $data['category_id'],
                'unit_id' => $data['unit_id'],
                'sku' => $data['sku'],
                'barcode' => $data['barcode'],
                'name' => $data['name'],
                'description' => $data['description'],
                'hsn_code' => $data['hsn_code'],
                'cost_price' => $data['cost_price'],
                'profit_percent' => $data['profit_percent'] ?? '7.00',
                'selling_price' => $data['selling_price'],
                'is_selling_price_overridden' => !empty($data['is_selling_price_overridden']) ? 1 : 0,
                'price_jump_enabled' => !empty($data['price_jump_enabled']) ? 1 : 0,
                'price_jump_base_price' => $data['price_jump_base_price'] ?? null,
                'price_jump_step' => $data['price_jump_step'] ?? null,
                'mrp' => $data['mrp'],
                'gst_rate' => $data['gst_rate'],
                'is_tax_inclusive' => $data['is_tax_inclusive'] ? 1 : 0,
                'tax_type' => $data['tax_type'],
                'min_stock_level' => $data['min_stock_level'],
                'is_active' => $data['is_active'] ? 1 : 0,
            ]
        );
    }

    public function generateNextSku(string $prefix = 'CL'): string
    {
        $cleanPrefix = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $prefix));
        if ($cleanPrefix === '') {
            $cleanPrefix = 'CL';
        }
        $row = $this->fetchOne('SELECT COALESCE(MAX(id), 0) AS max_id FROM products');
        $num = ((int) ($row['max_id'] ?? 0)) + 1;
        for ($i = 0; $i < 200; $i++) {
            $candidate = sprintf('%s-%03d', $cleanPrefix, $num + $i);
            if (!$this->existsBySku($candidate)) {
                return $candidate;
            }
        }
        return sprintf('%s-%s', $cleanPrefix, strtoupper(bin2hex(random_bytes(3))));
    }

    public function updateStock(int $id, string $newStock): void
    {
        $this->execute(
            'UPDATE products SET current_stock = :current_stock WHERE id = :id',
            ['id' => $id, 'current_stock' => $newStock]
        );
    }

    public function updateStatus(int $id, bool $isActive): void
    {
        $this->execute(
            'UPDATE products SET is_active = :is_active WHERE id = :id',
            ['id' => $id, 'is_active' => $isActive ? 1 : 0]
        );
    }

    public function updateImagePath(int $id, ?string $imagePath): void
    {
        $this->execute(
            'UPDATE products SET image_path = :image_path WHERE id = :id',
            ['id' => $id, 'image_path' => $imagePath]
        );
    }

    public function countByImagePath(string $imagePath, int $excludeId): int
    {
        $row = $this->fetchOne(
            'SELECT COUNT(*) AS cnt FROM products WHERE image_path = :image_path AND id != :id',
            ['image_path' => $imagePath, 'id' => $excludeId]
        );
        return (int) ($row['cnt'] ?? 0);
    }
}
