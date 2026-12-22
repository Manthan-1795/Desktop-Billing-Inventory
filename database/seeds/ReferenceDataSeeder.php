<?php

declare(strict_types=1);

use Phinx\Seed\AbstractSeed;

final class ReferenceDataSeeder extends AbstractSeed
{
    public function run(): void
    {
        $this->seedRoles();
        $this->seedUnits();
        $this->seedCategories();
        $this->seedExpenseCategories();
        $this->seedInitialSettings();
    }

    private function seedRoles(): void
    {
        $roles = [
            ['name' => 'Administrator', 'slug' => 'admin', 'description' => 'Full system access including settings, backups, and user management', 'is_system' => 1],
            ['name' => 'Manager', 'slug' => 'manager', 'description' => 'Manage inventory, purchases, billing, returns, and reports', 'is_system' => 1],
            ['name' => 'Cashier', 'slug' => 'cashier', 'description' => 'Create invoices, record customer payments, and view products', 'is_system' => 1],
            ['name' => 'Inventory Clerk', 'slug' => 'inventory_clerk', 'description' => 'Manage products, purchases, and stock adjustments', 'is_system' => 1],
        ];

        $check = $this->getAdapter()->getConnection()->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $insert = $this->getAdapter()->getConnection()->prepare(
            'INSERT INTO roles (name, slug, description, is_system) VALUES (?, ?, ?, ?)'
        );

        foreach ($roles as $role) {
            $check->execute([$role['slug']]);
            if ($check->fetchColumn() === false) {
                $insert->execute([$role['name'], $role['slug'], $role['description'], $role['is_system']]);
            }
        }
    }

    private function seedUnits(): void
    {
        $units = [
            ['name' => 'Pieces', 'short_name' => 'pcs', 'allow_decimal' => 0],
            ['name' => 'Kilograms', 'short_name' => 'kg', 'allow_decimal' => 1],
            ['name' => 'Grams', 'short_name' => 'g', 'allow_decimal' => 1],
            ['name' => 'Liters', 'short_name' => 'ltr', 'allow_decimal' => 1],
            ['name' => 'Milliliters', 'short_name' => 'ml', 'allow_decimal' => 1],
            ['name' => 'Meters', 'short_name' => 'mtr', 'allow_decimal' => 1],
            ['name' => 'Boxes', 'short_name' => 'box', 'allow_decimal' => 0],
            ['name' => 'Packets', 'short_name' => 'pkt', 'allow_decimal' => 0],
            ['name' => 'Dozens', 'short_name' => 'doz', 'allow_decimal' => 0],
        ];

        $check = $this->getAdapter()->getConnection()->prepare('SELECT id FROM units WHERE short_name = ? LIMIT 1');
        $insert = $this->getAdapter()->getConnection()->prepare(
            'INSERT INTO units (name, short_name, allow_decimal, is_active) VALUES (?, ?, ?, 1)'
        );

        foreach ($units as $unit) {
            $check->execute([$unit['short_name']]);
            if ($check->fetchColumn() === false) {
                $insert->execute([$unit['name'], $unit['short_name'], $unit['allow_decimal']]);
            }
        }
    }

    private function seedCategories(): void
    {
        $categories = [
            ['name' => 'Apparel', 'description' => "Women's clothing, ethnic wear, and textile goods"],
        ];

        $check = $this->getAdapter()->getConnection()->prepare('SELECT id FROM categories WHERE name = ? LIMIT 1');
        $insert = $this->getAdapter()->getConnection()->prepare(
            'INSERT INTO categories (name, description, is_active) VALUES (?, ?, 1)'
        );

        foreach ($categories as $category) {
            $check->execute([$category['name']]);
            if ($check->fetchColumn() === false) {
                $insert->execute([$category['name'], $category['description']]);
            }
        }
    }

    private function seedExpenseCategories(): void
    {
        $expenseCategories = [
            ['name' => 'Rent', 'description' => 'Shop, office, or warehouse rent'],
            ['name' => 'Utilities & Electricity', 'description' => 'Electricity, water, internet, and phone bills'],
            ['name' => 'Salaries & Wages', 'description' => 'Staff salaries and contract wages'],
            ['name' => 'Office Supplies', 'description' => 'Paper, ink, packaging, and consumables'],
            ['name' => 'Transport & Freight', 'description' => 'Delivery, courier, and freight charges'],
            ['name' => 'Maintenance & Repairs', 'description' => 'Equipment and premises maintenance'],
            ['name' => 'Miscellaneous', 'description' => 'Other operational expenses'],
        ];

        $check = $this->getAdapter()->getConnection()->prepare('SELECT id FROM expense_categories WHERE name = ? LIMIT 1');
        $insert = $this->getAdapter()->getConnection()->prepare(
            'INSERT INTO expense_categories (name, description, is_active) VALUES (?, ?, 1)'
        );

        foreach ($expenseCategories as $category) {
            $check->execute([$category['name']]);
            if ($check->fetchColumn() === false) {
                $insert->execute([$category['name'], $category['description']]);
            }
        }
    }

    private function seedInitialSettings(): void
    {
        $pdo = $this->getAdapter()->getConnection();

        $companyCount = (int) $pdo->query('SELECT COUNT(*) FROM company_settings')->fetchColumn();
        if ($companyCount === 0) {
            $stmt = $pdo->prepare(
                'INSERT INTO company_settings (company_name, state_name, state_code) VALUES (?, ?, ?)'
            );
            $stmt->execute(['My Business', null, null]);
        }

        $invoiceCount = (int) $pdo->query('SELECT COUNT(*) FROM invoice_settings')->fetchColumn();
        if ($invoiceCount === 0) {
            $stmt = $pdo->prepare(
                'INSERT INTO invoice_settings (
                    invoice_prefix, next_invoice_number, number_padding,
                    purchase_prefix, next_purchase_number,
                    sales_return_prefix, next_sales_return_number,
                    purchase_return_prefix, next_purchase_return_number,
                    default_tax_inclusive, default_payment_terms, footer_note
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                'INV-', 1, 5,
                'PUR-', 1,
                'SRN-', 1,
                'PRN-', 1,
                0,
                'Due on receipt',
                'Thank you for your business.',
            ]);
        }
    }
}
