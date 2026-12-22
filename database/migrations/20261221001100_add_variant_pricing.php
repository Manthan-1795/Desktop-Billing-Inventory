<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddVariantPricing extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('product_variants');
        if (!$table->hasColumn('cost_price')) {
            $table
                ->addColumn('cost_price', 'decimal', [
                    'precision' => 12,
                    'scale' => 2,
                    'null' => true,
                    'after' => 'variant_sku',
                ])
                ->addColumn('selling_price', 'decimal', [
                    'precision' => 12,
                    'scale' => 2,
                    'null' => true,
                    'after' => 'cost_price',
                ])
                ->addColumn('mrp', 'decimal', [
                    'precision' => 12,
                    'scale' => 2,
                    'null' => true,
                    'after' => 'selling_price',
                ])
                ->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('product_variants');
        if ($table->hasColumn('cost_price')) {
            $table
                ->removeColumn('cost_price')
                ->removeColumn('selling_price')
                ->removeColumn('mrp')
                ->update();
        }
    }
}
