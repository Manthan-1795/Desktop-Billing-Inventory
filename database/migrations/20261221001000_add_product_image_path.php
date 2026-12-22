<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddProductImagePath extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('products');
        if (!$table->hasColumn('image_path')) {
            $table
                ->addColumn('image_path', 'string', [
                    'limit' => 255,
                    'null' => true,
                    'after' => 'hsn_code',
                ])
                ->update();
        }
    }

    public function down(): void
    {
        $table = $this->table('products');
        if ($table->hasColumn('image_path')) {
            $table->removeColumn('image_path')->update();
        }
    }
}
