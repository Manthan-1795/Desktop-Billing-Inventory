<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddSmartPricingDocsAndHistory extends AbstractMigration
{
    public function up(): void
    {
        $products = $this->table('products');
        if (!$products->hasColumn('profit_percent')) {
            $products
                ->addColumn('profit_percent', 'decimal', [
                    'precision' => 6,
                    'scale' => 2,
                    'null' => false,
                    'default' => '7.00',
                    'after' => 'cost_price',
                ])
                ->addColumn('is_selling_price_overridden', 'boolean', [
                    'null' => false,
                    'default' => false,
                    'after' => 'selling_price',
                ])
                ->update();

            // Preserve existing products whose selling_price differs from 7% markup so edits don't unexpectedly overwrite them
            $this->execute(
                'UPDATE products
                 SET is_selling_price_overridden = 1
                 WHERE selling_price > 0
                   AND ABS(selling_price - ROUND(cost_price + (cost_price * 7.00 / 100), 2)) > 0.01'
            );
        }

        $variants = $this->table('product_variants');
        if (!$variants->hasColumn('profit_percent')) {
            $variants
                ->addColumn('profit_percent', 'decimal', [
                    'precision' => 6,
                    'scale' => 2,
                    'null' => true,
                    'after' => 'cost_price',
                ])
                ->addColumn('is_selling_price_overridden', 'boolean', [
                    'null' => false,
                    'default' => false,
                    'after' => 'selling_price',
                ])
                ->update();

            $this->execute(
                'UPDATE product_variants
                 SET is_selling_price_overridden = 1
                 WHERE selling_price IS NOT NULL
                   AND cost_price IS NOT NULL
                   AND ABS(selling_price - ROUND(cost_price + (cost_price * 7.00 / 100), 2)) > 0.01'
            );
        }

        if (!$this->hasTable('product_documents')) {
            $this->table('product_documents')
                ->addColumn('product_id', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('display_name', 'string', ['limit' => 180, 'null' => false])
                ->addColumn('original_filename', 'string', ['limit' => 255, 'null' => false])
                ->addColumn('stored_filename', 'string', ['limit' => 255, 'null' => false])
                ->addColumn('category', 'string', ['limit' => 60, 'null' => false, 'default' => 'Other'])
                ->addColumn('mime_type', 'string', ['limit' => 120, 'null' => false])
                ->addColumn('file_size', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('created_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
                ->addColumn('updated_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['product_id'])
                ->addForeignKey('product_id', 'products', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
                ->create();
        }

        if (!$this->hasTable('product_price_history')) {
            $this->table('product_price_history')
                ->addColumn('product_id', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('variant_id', 'integer', ['signed' => false, 'null' => true])
                ->addColumn('previous_cost_price', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
                ->addColumn('new_cost_price', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
                ->addColumn('previous_profit_percent', 'decimal', ['precision' => 6, 'scale' => 2, 'null' => true])
                ->addColumn('new_profit_percent', 'decimal', ['precision' => 6, 'scale' => 2, 'null' => true])
                ->addColumn('previous_selling_price', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
                ->addColumn('new_selling_price', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
                ->addColumn('was_manual_override', 'boolean', ['null' => false, 'default' => false])
                ->addColumn('is_manual_override', 'boolean', ['null' => false, 'default' => false])
                ->addColumn('change_source', 'string', ['limit' => 40, 'null' => false, 'default' => 'product_edit'])
                ->addColumn('changed_by', 'string', ['limit' => 120, 'null' => true])
                ->addColumn('created_at', 'datetime', ['null' => false, 'default' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['product_id', 'created_at'])
                ->addForeignKey('product_id', 'products', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
                ->addForeignKey('variant_id', 'product_variants', 'id', ['delete' => 'CASCADE', 'update' => 'NO_ACTION'])
                ->create();
        }
    }

    public function down(): void
    {
        if ($this->hasTable('product_price_history')) {
            $this->table('product_price_history')->drop()->save();
        }
        if ($this->hasTable('product_documents')) {
            $this->table('product_documents')->drop()->save();
        }
        $variants = $this->table('product_variants');
        if ($variants->hasColumn('profit_percent')) {
            $variants
                ->removeColumn('profit_percent')
                ->removeColumn('is_selling_price_overridden')
                ->update();
        }
        $products = $this->table('products');
        if ($products->hasColumn('profit_percent')) {
            $products
                ->removeColumn('profit_percent')
                ->removeColumn('is_selling_price_overridden')
                ->update();
        }
    }
}
