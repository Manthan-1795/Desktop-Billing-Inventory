<?php

declare(strict_types=1);

namespace App\Models;

final class ProductPriceHistoryRepository extends BaseRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function findByProductId(int $productId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return $this->fetchAll(
            "SELECT
                h.*,
                pv.size AS variant_size,
                pv.colour AS variant_colour
             FROM product_price_history h
             LEFT JOIN product_variants pv ON pv.id = h.variant_id
             WHERE h.product_id = :product_id
             ORDER BY h.created_at DESC, h.id DESC
             LIMIT {$limit}",
            ['product_id' => $productId]
        );
    }

    public function insert(array $data): int
    {
        $this->execute(
            'INSERT INTO product_price_history (
                product_id, variant_id,
                previous_cost_price, new_cost_price,
                previous_profit_percent, new_profit_percent,
                previous_selling_price, new_selling_price,
                was_manual_override, is_manual_override,
                change_source, changed_by
            ) VALUES (
                :product_id, :variant_id,
                :previous_cost_price, :new_cost_price,
                :previous_profit_percent, :new_profit_percent,
                :previous_selling_price, :new_selling_price,
                :was_manual_override, :is_manual_override,
                :change_source, :changed_by
            )',
            [
                'product_id' => $data['product_id'],
                'variant_id' => $data['variant_id'] ?? null,
                'previous_cost_price' => $data['previous_cost_price'] ?? null,
                'new_cost_price' => $data['new_cost_price'] ?? null,
                'previous_profit_percent' => $data['previous_profit_percent'] ?? null,
                'new_profit_percent' => $data['new_profit_percent'] ?? null,
                'previous_selling_price' => $data['previous_selling_price'] ?? null,
                'new_selling_price' => $data['new_selling_price'] ?? null,
                'was_manual_override' => !empty($data['was_manual_override']) ? 1 : 0,
                'is_manual_override' => !empty($data['is_manual_override']) ? 1 : 0,
                'change_source' => $data['change_source'] ?? 'product_edit',
                'changed_by' => $data['changed_by'] ?? null,
            ]
        );
        return (int) $this->db()->lastInsertId();
    }
}
