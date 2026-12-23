<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddPriceJumpingToProducts extends AbstractMigration
{
    public function up(): void
    {
        $products = $this->table('products');
        if (!$products->hasColumn('price_jump_enabled')) {
            $products
                ->addColumn('price_jump_enabled', 'boolean', [
                    'null' => false,
                    'default' => false,
                    'after' => 'is_selling_price_overridden',
                ])
                ->addColumn('price_jump_base_price', 'decimal', [
                    'precision' => 12,
                    'scale' => 2,
                    'null' => true,
                    'after' => 'price_jump_enabled',
                ])
                ->addColumn('price_jump_step', 'decimal', [
                    'precision' => 12,
                    'scale' => 2,
                    'null' => true,
                    'after' => 'price_jump_base_price',
                ])
                ->update();
        }
    }

    public function down(): void
    {
        $products = $this->table('products');
        if ($products->hasColumn('price_jump_enabled')) {
            $products
                ->removeColumn('price_jump_step')
                ->removeColumn('price_jump_base_price')
                ->removeColumn('price_jump_enabled')
                ->update();
        }
    }
}
