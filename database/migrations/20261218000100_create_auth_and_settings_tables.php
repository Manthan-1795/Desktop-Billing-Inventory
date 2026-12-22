<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateAuthAndSettingsTables extends AbstractMigration
{
    public function change(): void
    {
        $this->table('roles')
            ->addColumn('name', 'string', ['limit' => 80, 'null' => false])
            ->addColumn('slug', 'string', ['limit' => 80, 'null' => false])
            ->addColumn('description', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('is_system', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['name'], ['unique' => true, 'name' => 'uq_roles_name'])
            ->addIndex(['slug'], ['unique' => true, 'name' => 'uq_roles_slug'])
            ->create();

        $this->table('users')
            ->addColumn('role_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('full_name', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('username', 'string', ['limit' => 80, 'null' => false])
            ->addColumn('email', 'string', ['limit' => 150, 'null' => true])
            ->addColumn('password_hash', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('is_active', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('last_login_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['username'], ['unique' => true, 'name' => 'uq_users_username'])
            ->addIndex(['email'], ['unique' => true, 'name' => 'uq_users_email'])
            ->addIndex(['role_id'], ['name' => 'idx_users_role_id'])
            ->addForeignKey('role_id', 'roles', 'id', ['delete' => 'RESTRICT', 'update' => 'CASCADE', 'constraint' => 'fk_users_role'])
            ->create();

        $this->table('company_settings')
            ->addColumn('company_name', 'string', ['limit' => 150, 'null' => false])
            ->addColumn('legal_name', 'string', ['limit' => 180, 'null' => true])
            ->addColumn('gstin', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('pan', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('state_name', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('state_code', 'char', ['limit' => 2, 'null' => true])
            ->addColumn('phone', 'string', ['limit' => 30, 'null' => true])
            ->addColumn('email', 'string', ['limit' => 150, 'null' => true])
            ->addColumn('website', 'string', ['limit' => 150, 'null' => true])
            ->addColumn('address_line1', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('address_line2', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('city', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('pincode', 'string', ['limit' => 15, 'null' => true])
            ->addColumn('logo_path', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('updated_by', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addForeignKey('updated_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_company_settings_updated_by'])
            ->create();

        $this->table('invoice_settings')
            ->addColumn('invoice_prefix', 'string', ['limit' => 20, 'default' => 'INV-', 'null' => false])
            ->addColumn('next_invoice_number', 'integer', ['signed' => false, 'default' => 1, 'null' => false])
            ->addColumn('number_padding', 'integer', ['signed' => false, 'default' => 5, 'null' => false])
            ->addColumn('purchase_prefix', 'string', ['limit' => 20, 'default' => 'PUR-', 'null' => false])
            ->addColumn('next_purchase_number', 'integer', ['signed' => false, 'default' => 1, 'null' => false])
            ->addColumn('sales_return_prefix', 'string', ['limit' => 20, 'default' => 'SRN-', 'null' => false])
            ->addColumn('next_sales_return_number', 'integer', ['signed' => false, 'default' => 1, 'null' => false])
            ->addColumn('purchase_return_prefix', 'string', ['limit' => 20, 'default' => 'PRN-', 'null' => false])
            ->addColumn('next_purchase_return_number', 'integer', ['signed' => false, 'default' => 1, 'null' => false])
            ->addColumn('default_tax_inclusive', 'boolean', ['default' => false, 'null' => false])
            ->addColumn('default_payment_terms', 'string', ['limit' => 120, 'null' => true])
            ->addColumn('terms_and_conditions', 'text', ['null' => true])
            ->addColumn('footer_note', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('bank_name', 'string', ['limit' => 120, 'null' => true])
            ->addColumn('bank_account_number', 'string', ['limit' => 50, 'null' => true])
            ->addColumn('bank_ifsc', 'string', ['limit' => 20, 'null' => true])
            ->addColumn('upi_id', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('updated_by', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addForeignKey('updated_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_invoice_settings_updated_by'])
            ->create();

        $this->table('audit_logs', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('action', 'string', ['limit' => 80, 'null' => false])
            ->addColumn('entity_type', 'string', ['limit' => 80, 'null' => false])
            ->addColumn('entity_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('old_values', 'json', ['null' => true])
            ->addColumn('new_values', 'json', ['null' => true])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'null' => false])
            ->addIndex(['user_id'], ['name' => 'idx_audit_logs_user_id'])
            ->addIndex(['entity_type', 'entity_id'], ['name' => 'idx_audit_logs_entity'])
            ->addIndex(['created_at'], ['name' => 'idx_audit_logs_created_at'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE', 'constraint' => 'fk_audit_logs_user'])
            ->create();
    }
}
