<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddVariantBarcodes extends AbstractMigration
{
    public function up(): void
    {
        if (!$this->hasTable('barcode_sequences')) {
            $this->table('barcode_sequences', ['id' => false, 'primary_key' => ['id']])
                ->addColumn('id', 'integer', ['signed' => false, 'null' => false])
                ->addColumn('next_val', 'biginteger', ['signed' => false, 'null' => false, 'default' => 1])
                ->create();

            $this->execute('INSERT INTO barcode_sequences (id, next_val) VALUES (1, 1)');
        }

        $variants = $this->table('product_variants');
        if (!$variants->hasColumn('barcode')) {
            $variants
                ->addColumn('barcode', 'string', [
                    'limit' => 32,
                    'null' => true,
                    'after' => 'variant_sku',
                ])
                ->addIndex(['barcode'], ['unique' => true, 'name' => 'uq_product_variants_barcode'])
                ->update();
        }

        // Backfill all existing variants that do not yet have a barcode
        $rows = $this->fetchAll('SELECT id FROM product_variants WHERE barcode IS NULL OR barcode = \'\' ORDER BY id ASC');
        $seqRow = $this->fetchRow('SELECT next_val FROM barcode_sequences WHERE id = 1');
        $nextVal = isset($seqRow['next_val']) ? (int) $seqRow['next_val'] : 1;

        foreach ($rows as $row) {
            $vid = (int) $row['id'];
            $code = sprintf('BC%06d', $nextVal);
            $nextVal++;
            $this->execute(sprintf("UPDATE product_variants SET barcode = '%s' WHERE id = %d", $code, $vid));
        }

        $this->execute(sprintf('UPDATE barcode_sequences SET next_val = %d WHERE id = 1', $nextVal));
    }

    public function down(): void
    {
        $variants = $this->table('product_variants');
        if ($variants->hasColumn('barcode')) {
            $variants
                ->removeIndexByName('uq_product_variants_barcode')
                ->removeColumn('barcode')
                ->update();
        }

        if ($this->hasTable('barcode_sequences')) {
            $this->table('barcode_sequences')->drop()->save();
        }
    }
}
