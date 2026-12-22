<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateStockAndExpensesTables extends AbstractMigration
{
    public function change(): void
    {
        $this->table('stock_adjustments')
            ->addColumn('adjustment_number', 'string', ['limit' => 40, 'null' => false])
            ->addColumn('adjustment_date', 'date', ['null' => false])
            ->addColumn('reason_type', 'enum', ['values' => ['damage', 'loss', 'expired', 'audit_correction', 'opening_stock', 'other'], 'null' => false])
            ->addColumn('notes', 'text', ['null' => true])
            ->addColumn('status', 'enum', ['values' => ['completed', 'cancelled'], 'default' => 'completed', 'null' => false])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['adjustment_number'], ['unique' => true, 'name' => 'uq_stock_adjustments_number'])
            ->addIndex(['adjustment_date'], ['name' => 'idx_stock_adjustments_date'])
            ->addForeignKey('created_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_stock_adjustments_created_by'])
            ->create();

        $this->table('stock_adjustment_items')
            ->addColumn('stock_adjustment_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('product_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('direction', 'enum', ['values' => ['increase', 'decrease'], 'null' => false])
            ->addColumn('quantity', 'decimal', ['precision' => 12, 'scale' => 3, 'null' => false])
            ->addColumn('unit_cost', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('notes', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['stock_adjustment_id'], ['name' => 'idx_sa_items_adjustment_id'])
            ->addIndex(['product_id'], ['name' => 'idx_sa_items_product_id'])
            ->addForeignKey('stock_adjustment_id', 'stock_adjustments', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE', 'constraint' => 'fk_sa_items_adjustment'])
            ->addForeignKey('product_id', 'products', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_sa_items_product'])
            ->create();

        $this->table('stock_movements', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('product_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('movement_type', 'enum', [
                'values' => [
                    'opening',
                    'purchase',
                    'sale',
                    'sales_return',
                    'purchase_return',
                    'adjustment_in',
                    'adjustment_out',
                    'invoice_cancel',
                    'purchase_cancel',
                ],
                'null' => false,
            ])
            ->addColumn('quantity_change', 'decimal', ['precision' => 12, 'scale' => 3, 'null' => false])
            ->addColumn('balance_after', 'decimal', ['precision' => 12, 'scale' => 3, 'null' => false])
            ->addColumn('unit_cost', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true])
            ->addColumn('reference_type', 'string', ['limit' => 50, 'null' => false])
            ->addColumn('reference_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('notes', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['product_id', 'created_at'], ['name' => 'idx_stock_movements_product_date'])
            ->addIndex(['reference_type', 'reference_id'], ['name' => 'idx_stock_movements_reference'])
            ->addForeignKey('product_id', 'products', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_stock_movements_product'])
            ->addForeignKey('created_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_stock_movements_created_by'])
            ->create();

        $this->table('expense_categories')
            ->addColumn('name', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('description', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['name'], ['unique' => true, 'name' => 'uq_expense_categories_name'])
            ->create();

        $this->table('expenses')
            ->addColumn('expense_category_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('expense_number', 'string', ['limit' => 40, 'null' => false])
            ->addColumn('expense_date', 'date', ['null' => false])
            ->addColumn('title', 'string', ['limit' => 150, 'null' => false])
            ->addColumn('vendor_name', 'string', ['limit' => 150, 'null' => true])
            ->addColumn('amount', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('gst_amount', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00', 'null' => false])
            ->addColumn('total_amount', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => false])
            ->addColumn('payment_method', 'enum', ['values' => ['cash', 'upi', 'card', 'bank_transfer', 'cheque', 'other'], 'null' => false])
            ->addColumn('reference_number', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('notes', 'text', ['null' => true])
            ->addColumn('status', 'enum', ['values' => ['recorded', 'cancelled'], 'default' => 'recorded', 'null' => false])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['expense_number'], ['unique' => true, 'name' => 'uq_expenses_number'])
            ->addIndex(['expense_category_id'], ['name' => 'idx_expenses_category_id'])
            ->addIndex(['expense_date'], ['name' => 'idx_expenses_date'])
            ->addForeignKey('expense_category_id', 'expense_categories', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_expenses_category'])
            ->addForeignKey('created_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_expenses_created_by'])
            ->create();
    }
}
