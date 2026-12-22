<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class RestrictCategoriesToApparel extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("
            INSERT INTO categories (name, description, is_active)
            SELECT 'Apparel', 'Women''s clothing, ethnic wear, and textile goods', 1
            FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM categories WHERE LOWER(name) = 'apparel')
        ");

        $this->execute("
            UPDATE categories
            SET is_active = 1
            WHERE LOWER(name) = 'apparel'
        ");

        $this->execute("
            UPDATE categories
            SET is_active = 0
            WHERE LOWER(name) <> 'apparel'
        ");
    }

    public function down(): void
    {
        $this->execute('UPDATE categories SET is_active = 1');
    }
}
