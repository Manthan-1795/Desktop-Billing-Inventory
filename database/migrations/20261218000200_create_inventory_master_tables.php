<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateInventoryMasterTables extends AbstractMigration
{
    public function change(): void
    {
        $this->table('categories')
            ->addColumn('name', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('description', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['name'], ['unique' => true, 'name' => 'uq_categories_name'])
            ->create();

        $this->table('units')
            ->addColumn('name', 'string', ['limit' => 80, 'null' => false])
            ->addColumn('short_name', 'string', ['limit' => 20, 'null' => false])
            ->addColumn('allow_decimal', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['name'], ['unique' => true, 'name' => 'uq_units_name'])
            ->addIndex(['short_name'], ['unique' => true, 'name' => 'uq_units_short_name'])
            ->create();

        $this->table('products')
            ->addColumn('category_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('unit_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('sku', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('barcode', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('name', 'string', ['limit' => 180, 'null' => false])
            ->addColumn('description', 'text', ['null' => true])
            ->addColumn('hsn_code', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('cost_price', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00', 'null' => false])
            ->addColumn('selling_price', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00', 'null' => false])
            ->addColumn('mrp', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('gst_rate', 'decimal', ['precision' => 5, 'scale' => 2, 'default' => '0.00', 'null' => false])
            ->addColumn('is_tax_inclusive', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('tax_type', 'enum', ['values' => ['taxable', 'exempt', 'zero_rated', 'non_gst'], 'default' => 'taxable', 'null' => false])
            ->addColumn('min_stock_level', 'decimal', ['precision' => 12, 'scale' => 3, 'default' => '0.000', 'null' => false])
            ->addColumn('current_stock', 'decimal', ['precision' => 12, 'scale' => 3, 'default' => '0.000', 'null' => false])
            ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['sku'], ['unique' => true, 'name' => 'uq_products_sku'])
            ->addIndex(['barcode'], ['unique' => true, 'name' => 'uq_products_barcode'])
            ->addIndex(['name'], ['name' => 'idx_products_name'])
            ->addIndex(['hsn_code'], ['name' => 'idx_products_hsn_code'])
            ->addIndex(['category_id'], ['name' => 'idx_products_category_id'])
            ->addIndex(['unit_id'], ['name' => 'idx_products_unit_id'])
            ->addIndex(['is_active'], ['name' => 'idx_products_is_active'])
            ->addForeignKey('category_id', 'categories', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_products_category'])
            ->addForeignKey('unit_id', 'units', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_products_unit'])
            ->addForeignKey('created_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_products_created_by'])
            ->create();
    }
}
