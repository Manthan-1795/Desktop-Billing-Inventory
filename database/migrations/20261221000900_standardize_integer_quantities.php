<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class StandardizeIntegerQuantities extends AbstractMigration
{
    public function up(): void
    {
        $checks = [
            'products' => ['current_stock', 'min_stock_level'],
            'product_variants' => ['current_stock', 'min_stock_level'],
            'purchase_items' => ['quantity'],
            'invoice_items' => ['quantity'],
            'stock_adjustment_items' => ['quantity'],
            'stock_movements' => ['quantity_change', 'balance_after'],
            'sales_return_items' => ['quantity'],
            'purchase_return_items' => ['quantity'],
        ];

        $pdo = $this->getAdapter()->getConnection();
        foreach ($checks as $table => $cols) {
            foreach ($cols as $col) {
                $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}` WHERE MOD(`{$col}`, 1) <> 0")->fetchColumn();
                if ($cnt > 0) {
                    throw new RuntimeException("Cannot migrate {$table}.{$col} to integer: {$cnt} fractional row(s) found.");
                }
            }
        }

        $this->execute('ALTER TABLE products MODIFY current_stock INT UNSIGNED NOT NULL DEFAULT 0, MODIFY min_stock_level INT UNSIGNED NOT NULL DEFAULT 0');
        $this->execute('ALTER TABLE product_variants MODIFY current_stock INT UNSIGNED NOT NULL DEFAULT 0, MODIFY min_stock_level INT UNSIGNED NOT NULL DEFAULT 0');
        $this->execute('ALTER TABLE purchase_items MODIFY quantity INT UNSIGNED NOT NULL');
        $this->execute('ALTER TABLE invoice_items MODIFY quantity INT UNSIGNED NOT NULL');
        $this->execute('ALTER TABLE stock_adjustment_items MODIFY quantity INT UNSIGNED NOT NULL');
        $this->execute('ALTER TABLE stock_movements MODIFY quantity_change INT NOT NULL, MODIFY balance_after INT UNSIGNED NOT NULL');
        $this->execute('ALTER TABLE sales_return_items MODIFY quantity INT UNSIGNED NOT NULL');
        $this->execute('ALTER TABLE purchase_return_items MODIFY quantity INT UNSIGNED NOT NULL');
    }

    public function down(): void
    {
        $this->execute('ALTER TABLE products MODIFY current_stock DECIMAL(12,3) NOT NULL DEFAULT 0.000, MODIFY min_stock_level DECIMAL(12,3) NOT NULL DEFAULT 0.000');
        $this->execute('ALTER TABLE product_variants MODIFY current_stock DECIMAL(12,3) NOT NULL DEFAULT 0.000, MODIFY min_stock_level DECIMAL(12,3) NOT NULL DEFAULT 0.000');
        $this->execute('ALTER TABLE purchase_items MODIFY quantity DECIMAL(12,3) NOT NULL');
        $this->execute('ALTER TABLE invoice_items MODIFY quantity DECIMAL(12,3) NOT NULL');
        $this->execute('ALTER TABLE stock_adjustment_items MODIFY quantity DECIMAL(12,3) NOT NULL');
        $this->execute('ALTER TABLE stock_movements MODIFY quantity_change DECIMAL(12,3) NOT NULL, MODIFY balance_after DECIMAL(12,3) NOT NULL');
        $this->execute('ALTER TABLE sales_return_items MODIFY quantity DECIMAL(12,3) NOT NULL');
        $this->execute('ALTER TABLE purchase_return_items MODIFY quantity DECIMAL(12,3) NOT NULL');
    }
}
