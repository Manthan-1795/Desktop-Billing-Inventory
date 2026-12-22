<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddProductVariantsForClothing extends AbstractMigration
{
    public function up(): void
    {
        $this->table('product_variants')
            ->addColumn('product_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('size', 'string', ['limit' => 30, 'null' => false])
            ->addColumn('colour', 'string', ['limit' => 60, 'null' => false])
            ->addColumn('colour_hex', 'string', ['limit' => 16, 'null' => true])
            ->addColumn('variant_sku', 'string', ['limit' => 96, 'null' => true])
            ->addColumn('current_stock', 'decimal', ['precision' => 12, 'scale' => 3, 'default' => '0.000', 'null' => false])
            ->addColumn('min_stock_level', 'decimal', ['precision' => 12, 'scale' => 3, 'default' => '0.000', 'null' => false])
            ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['product_id', 'size', 'colour'], ['unique' => true, 'name' => 'uq_product_variants_combo'])
            ->addIndex(['variant_sku'], ['unique' => true, 'name' => 'uq_product_variants_sku'])
            ->addIndex(['product_id'], ['name' => 'idx_product_variants_product_id'])
            ->addIndex(['size', 'colour'], ['name' => 'idx_product_variants_size_colour'])
            ->addForeignKey('product_id', 'products', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_product_variants_product'])
            ->create();

        $this->table('purchase_items')
            ->addColumn('variant_id', 'integer', ['signed' => false, 'null' => true, 'after' => 'product_id'])
            ->addColumn('size_snapshot', 'string', ['limit' => 30, 'null' => true, 'after' => 'sku'])
            ->addColumn('colour_snapshot', 'string', ['limit' => 60, 'null' => true, 'after' => 'size_snapshot'])
            ->addIndex(['variant_id'], ['name' => 'idx_purchase_items_variant_id'])
            ->addForeignKey('variant_id', 'product_variants', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_purchase_items_variant'])
            ->update();

        $this->table('invoice_items')
            ->addColumn('variant_id', 'integer', ['signed' => false, 'null' => true, 'after' => 'product_id'])
            ->addColumn('size_snapshot', 'string', ['limit' => 30, 'null' => true, 'after' => 'sku'])
            ->addColumn('colour_snapshot', 'string', ['limit' => 60, 'null' => true, 'after' => 'size_snapshot'])
            ->addIndex(['variant_id'], ['name' => 'idx_invoice_items_variant_id'])
            ->addForeignKey('variant_id', 'product_variants', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_invoice_items_variant'])
            ->update();

        $this->table('stock_adjustment_items')
            ->addColumn('variant_id', 'integer', ['signed' => false, 'null' => true, 'after' => 'product_id'])
            ->addIndex(['variant_id'], ['name' => 'idx_sa_items_variant_id'])
            ->addForeignKey('variant_id', 'product_variants', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_sa_items_variant'])
            ->update();

        $this->table('stock_movements')
            ->addColumn('variant_id', 'integer', ['signed' => false, 'null' => true, 'after' => 'product_id'])
            ->addIndex(['variant_id', 'created_at'], ['name' => 'idx_stock_movements_variant_date'])
            ->addForeignKey('variant_id', 'product_variants', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_stock_movements_variant'])
            ->update();

        $this->table('sales_return_items')
            ->addColumn('variant_id', 'integer', ['signed' => false, 'null' => true, 'after' => 'product_id'])
            ->addIndex(['variant_id'], ['name' => 'idx_sr_items_variant_id'])
            ->addForeignKey('variant_id', 'product_variants', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_sr_items_variant'])
            ->update();

        $this->table('purchase_return_items')
            ->addColumn('variant_id', 'integer', ['signed' => false, 'null' => true, 'after' => 'product_id'])
            ->addIndex(['variant_id'], ['name' => 'idx_pr_items_variant_id'])
            ->addForeignKey('variant_id', 'product_variants', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_pr_items_variant'])
            ->update();

        // Migrate existing product-level stock into a Default variant per product
        $this->execute("
            INSERT INTO product_variants (product_id, size, colour, colour_hex, variant_sku, current_stock, min_stock_level, is_active)
            SELECT p.id, 'Default', 'Default', '#64748b', CONCAT(p.sku, '-DEFAULT'), p.current_stock, p.min_stock_level, p.is_active
            FROM products p
            LEFT JOIN product_variants pv ON pv.product_id = p.id
            WHERE pv.id IS NULL
        ");

        // Backfill existing transaction & movement records to their product's Default variant
        $this->execute("
            UPDATE purchase_items pi
            INNER JOIN product_variants pv ON pv.product_id = pi.product_id AND pv.size = 'Default' AND pv.colour = 'Default'
            SET pi.variant_id = pv.id,
                pi.size_snapshot = COALESCE(pi.size_snapshot, 'Default'),
                pi.colour_snapshot = COALESCE(pi.colour_snapshot, 'Default')
            WHERE pi.variant_id IS NULL
        ");

        $this->execute("
            UPDATE invoice_items ii
            INNER JOIN product_variants pv ON pv.product_id = ii.product_id AND pv.size = 'Default' AND pv.colour = 'Default'
            SET ii.variant_id = pv.id,
                ii.size_snapshot = COALESCE(ii.size_snapshot, 'Default'),
                ii.colour_snapshot = COALESCE(ii.colour_snapshot, 'Default')
            WHERE ii.variant_id IS NULL
        ");

        $this->execute("
            UPDATE stock_adjustment_items sai
            INNER JOIN product_variants pv ON pv.product_id = sai.product_id AND pv.size = 'Default' AND pv.colour = 'Default'
            SET sai.variant_id = pv.id
            WHERE sai.variant_id IS NULL
        ");

        $this->execute("
            UPDATE stock_movements sm
            INNER JOIN product_variants pv ON pv.product_id = sm.product_id AND pv.size = 'Default' AND pv.colour = 'Default'
            SET sm.variant_id = pv.id
            WHERE sm.variant_id IS NULL
        ");

        $this->execute("
            UPDATE sales_return_items sri
            INNER JOIN product_variants pv ON pv.product_id = sri.product_id AND pv.size = 'Default' AND pv.colour = 'Default'
            SET sri.variant_id = pv.id
            WHERE sri.variant_id IS NULL
        ");

        $this->execute("
            UPDATE purchase_return_items pri
            INNER JOIN product_variants pv ON pv.product_id = pri.product_id AND pv.size = 'Default' AND pv.colour = 'Default'
            SET pri.variant_id = pv.id
            WHERE pri.variant_id IS NULL
        ");
    }

    public function down(): void
    {
        $this->table('purchase_return_items')->dropForeignKey('variant_id')->removeIndex(['variant_id'])->removeColumn('variant_id')->update();
        $this->table('sales_return_items')->dropForeignKey('variant_id')->removeIndex(['variant_id'])->removeColumn('variant_id')->update();
        $this->table('stock_movements')->dropForeignKey('variant_id')->removeIndex(['variant_id', 'created_at'])->removeColumn('variant_id')->update();
        $this->table('stock_adjustment_items')->dropForeignKey('variant_id')->removeIndex(['variant_id'])->removeColumn('variant_id')->update();
        $this->table('invoice_items')->dropForeignKey('variant_id')->removeIndex(['variant_id'])->removeColumn('variant_id')->removeColumn('size_snapshot')->removeColumn('colour_snapshot')->update();
        $this->table('purchase_items')->dropForeignKey('variant_id')->removeIndex(['variant_id'])->removeColumn('variant_id')->removeColumn('size_snapshot')->removeColumn('colour_snapshot')->update();
        $this->table('product_variants')->drop()->save();
    }
}
