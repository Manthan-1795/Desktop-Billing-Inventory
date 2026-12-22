<?php

declare(strict_types=1);

namespace App\Models;

final class InventoryRepository extends BaseRepository
{
    public function getSummaryMetrics(): array
    {
        $prodRow = $this->fetchOne('SELECT COUNT(*) AS total_products FROM products');
        $varRow = $this->fetchOne(
            "SELECT
                COALESCE(SUM(CASE WHEN p.is_active = 1 AND pv.is_active = 1 AND pv.min_stock_level > 0 AND pv.current_stock > 0 AND pv.current_stock <= pv.min_stock_level THEN 1 ELSE 0 END), 0) AS low_stock_count,
                COALESCE(SUM(CASE WHEN p.is_active = 1 AND pv.is_active = 1 AND pv.current_stock <= 0 THEN 1 ELSE 0 END), 0) AS out_of_stock_count,
                COALESCE(SUM(CASE WHEN p.is_active = 1 AND pv.is_active = 1 THEN pv.current_stock * COALESCE(pv.cost_price, p.cost_price) ELSE 0.00 END), 0.00) AS total_stock_value
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id"
        );

        return [
            'total_products' => (int) ($prodRow['total_products'] ?? 0),
            'low_stock_count' => (int) ($varRow['low_stock_count'] ?? 0),
            'out_of_stock_count' => (int) ($varRow['out_of_stock_count'] ?? 0),
            'total_stock_value' => number_format((float) ($varRow['total_stock_value'] ?? 0), 2, '.', ''),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getAlertVariants(?int $limit = null): array
    {
        $limitSql = $limit !== null ? 'LIMIT ' . max(1, min(5000, $limit)) : '';
        return $this->fetchAll(
            "SELECT
                pv.id AS variant_id,
                pv.product_id,
                p.name AS product_name,
                p.sku,
                p.image_path,
                pv.size,
                pv.colour,
                pv.colour_hex,
                pv.current_stock,
                pv.min_stock_level,
                u.short_name AS unit_short_name,
                c.name AS category_name
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             INNER JOIN units u ON u.id = p.unit_id
             INNER JOIN categories c ON c.id = p.category_id
             WHERE p.is_active = 1
               AND pv.is_active = 1
               AND (pv.current_stock <= 0 OR (pv.min_stock_level > 0 AND pv.current_stock <= pv.min_stock_level))
             ORDER BY (pv.current_stock <= 0) DESC,
                      (CAST(pv.current_stock AS SIGNED) - CAST(pv.min_stock_level AS SIGNED)) ASC,
                      p.name ASC,
                      pv.size ASC,
                      pv.colour ASC
             {$limitSql}"
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getAlertProducts(): array
    {
        return $this->fetchAll(
            "SELECT
                p.id,
                p.name,
                p.sku,
                p.image_path,
                p.current_stock,
                p.min_stock_level,
                u.short_name AS unit_short_name,
                c.name AS category_name
             FROM products p
             INNER JOIN units u ON u.id = p.unit_id
             INNER JOIN categories c ON c.id = p.category_id
             WHERE p.is_active = 1
               AND (p.current_stock <= 0 OR (p.min_stock_level > 0 AND p.current_stock <= p.min_stock_level))
             ORDER BY (p.current_stock <= 0) DESC, (CAST(p.current_stock AS SIGNED) - CAST(p.min_stock_level AS SIGNED)) ASC, p.name ASC
             LIMIT 50"
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getMovementsByProduct(int $productId, int $limit = 10): array
    {
        return $this->fetchAll(
            "SELECT
                sm.id,
                sm.product_id,
                sm.variant_id,
                pv.size AS variant_size,
                pv.colour AS variant_colour,
                sm.movement_type,
                sm.quantity_change,
                sm.balance_after,
                sm.unit_cost,
                sm.reference_type,
                sm.reference_id,
                sm.notes,
                sm.created_at
             FROM stock_movements sm
             LEFT JOIN product_variants pv ON pv.id = sm.variant_id
             WHERE sm.product_id = :product_id
             ORDER BY sm.created_at DESC, sm.id DESC
             LIMIT " . max(1, min(50, $limit)),
            ['product_id' => $productId]
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}}
     */
    public function paginateMovements(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['product_id'])) {
            $where[] = 'sm.product_id = :product_id';
            $params['product_id'] = (int) $filters['product_id'];
        }

        if (!empty($filters['movement_type'])) {
            $where[] = 'sm.movement_type = :movement_type';
            $params['movement_type'] = $filters['movement_type'];
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'DATE(sm.created_at) >= :date_from';
            $params['date_from'] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $where[] = 'DATE(sm.created_at) <= :date_to';
            $params['date_to'] = $filters['date_to'];
        }

        if (!empty($filters['search'])) {
            $where[] = '(p.name LIKE :s_name OR p.sku LIKE :s_sku OR sm.notes LIKE :s_notes OR sa.adjustment_number LIKE :s_adj)';
            $term = '%' . $filters['search'] . '%';
            $params['s_name'] = $term;
            $params['s_sku'] = $term;
            $params['s_notes'] = $term;
            $params['s_adj'] = $term;
        }

        if (!empty($filters['variant_id'])) {
            $where[] = 'sm.variant_id = :variant_id';
            $params['variant_id'] = (int) $filters['variant_id'];
        }
        if (!empty($filters['size'])) {
            $where[] = 'pv.size = :size';
            $params['size'] = (string) $filters['size'];
        }
        if (!empty($filters['colour'])) {
            $where[] = 'pv.colour = :colour';
            $params['colour'] = (string) $filters['colour'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $countRow = $this->fetchOne(
            "SELECT COUNT(*) AS total
             FROM stock_movements sm
             INNER JOIN products p ON p.id = sm.product_id
             LEFT JOIN product_variants pv ON pv.id = sm.variant_id
             LEFT JOIN stock_adjustments sa
               ON sm.reference_type = 'stock_adjustment' AND sm.reference_id = sa.id
             {$whereSql}",
            $params
        );
        $total = (int) ($countRow['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $items = $this->fetchAll(
            "SELECT
                sm.id,
                sm.product_id,
                sm.variant_id,
                pv.size AS variant_size,
                pv.colour AS variant_colour,
                p.name AS product_name,
                p.sku AS product_sku,
                u.short_name AS unit_short_name,
                sm.movement_type,
                sm.quantity_change,
                sm.balance_after,
                sm.unit_cost,
                sm.reference_type,
                sm.reference_id,
                sa.adjustment_number,
                sm.notes,
                sm.created_at
             FROM stock_movements sm
             INNER JOIN products p ON p.id = sm.product_id
             INNER JOIN units u ON u.id = p.unit_id
             LEFT JOIN product_variants pv ON pv.id = sm.variant_id
             LEFT JOIN stock_adjustments sa
               ON sm.reference_type = 'stock_adjustment' AND sm.reference_id = sa.id
             {$whereSql}
             ORDER BY sm.created_at DESC, sm.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    public function insertAdjustmentHeader(array $data): int
    {
        $this->execute(
            'INSERT INTO stock_adjustments (adjustment_number, adjustment_date, reason_type, notes, status)
             VALUES (:adjustment_number, :adjustment_date, :reason_type, :notes, :status)',
            [
                'adjustment_number' => $data['adjustment_number'],
                'adjustment_date' => $data['adjustment_date'],
                'reason_type' => $data['reason_type'],
                'notes' => $data['notes'],
                'status' => 'completed',
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function insertAdjustmentItem(array $data): int
    {
        $this->execute(
            'INSERT INTO stock_adjustment_items (stock_adjustment_id, product_id, variant_id, direction, quantity, unit_cost, notes)
             VALUES (:stock_adjustment_id, :product_id, :variant_id, :direction, :quantity, :unit_cost, :notes)',
            [
                'stock_adjustment_id' => $data['stock_adjustment_id'],
                'product_id' => $data['product_id'],
                'variant_id' => $data['variant_id'] ?? null,
                'direction' => $data['direction'],
                'quantity' => $data['quantity'],
                'unit_cost' => $data['unit_cost'],
                'notes' => $data['notes'],
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function insertMovement(array $data): int
    {
        $this->execute(
            'INSERT INTO stock_movements (
                product_id, variant_id, movement_type, quantity_change, balance_after,
                unit_cost, reference_type, reference_id, notes
             ) VALUES (
                :product_id, :variant_id, :movement_type, :quantity_change, :balance_after,
                :unit_cost, :reference_type, :reference_id, :notes
             )',
            [
                'product_id' => $data['product_id'],
                'variant_id' => $data['variant_id'] ?? null,
                'movement_type' => $data['movement_type'],
                'quantity_change' => $data['quantity_change'],
                'balance_after' => $data['balance_after'],
                'unit_cost' => $data['unit_cost'],
                'reference_type' => $data['reference_type'],
                'reference_id' => $data['reference_id'],
                'notes' => $data['notes'],
            ]
        );
        return (int) $this->db()->lastInsertId();
    }
}
