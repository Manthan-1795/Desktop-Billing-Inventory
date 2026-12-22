<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreatePartiesTables extends AbstractMigration
{
    public function change(): void
    {
        $this->table('customers')
            ->addColumn('name', 'string', ['limit' => 150, 'null' => false])
            ->addColumn('phone', 'string', ['limit' => 30, 'null' => true])
            ->addColumn('email', 'string', ['limit' => 150, 'null' => true])
            ->addColumn('gstin', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('state_name', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('state_code', 'char', ['limit' => 2, 'null' => true])
            ->addColumn('billing_address', 'text', ['null' => true])
            ->addColumn('shipping_address', 'text', ['null' => true])
            ->addColumn('opening_balance', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00', 'null' => false])
            ->addColumn('current_balance', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00', 'null' => false])
            ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('notes', 'text', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['name'], ['name' => 'idx_customers_name'])
            ->addIndex(['phone'], ['name' => 'idx_customers_phone'])
            ->addIndex(['gstin'], ['name' => 'idx_customers_gstin'])
            ->create();

        $this->table('suppliers')
            ->addColumn('name', 'string', ['limit' => 150, 'null' => false])
            ->addColumn('contact_person', 'string', ['limit' => 120, 'null' => true])
            ->addColumn('phone', 'string', ['limit' => 30, 'null' => true])
            ->addColumn('email', 'string', ['limit' => 150, 'null' => true])
            ->addColumn('gstin', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('state_name', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('state_code', 'char', ['limit' => 2, 'null' => true])
            ->addColumn('address', 'text', ['null' => true])
            ->addColumn('opening_balance', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00', 'null' => false])
            ->addColumn('current_balance', 'decimal', ['precision' => 12, 'scale' => 2, 'default' => '0.00', 'null' => false])
            ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('notes', 'text', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['name'], ['name' => 'idx_suppliers_name'])
            ->addIndex(['phone'], ['name' => 'idx_suppliers_phone'])
            ->addIndex(['gstin'], ['name' => 'idx_suppliers_gstin'])
            ->create();
    }
}
