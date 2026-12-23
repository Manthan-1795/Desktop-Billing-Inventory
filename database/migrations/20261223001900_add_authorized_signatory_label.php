<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddAuthorizedSignatoryLabel extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('company_settings');
        if (!$table->hasColumn('authorized_signatory_label')) {
            $table
                ->addColumn('authorized_signatory_label', 'string', [
                    'limit' => 120,
                    'null' => true,
                    'default' => 'Authorized Signatory',
                    'after' => 'barcode_footer_text',
                ])
                ->update();
        }
        $this->execute("UPDATE company_settings SET authorized_signatory_label = 'Authorized Signatory' WHERE authorized_signatory_label IS NULL");
    }

    public function down(): void
    {
        $table = $this->table('company_settings');
        if ($table->hasColumn('authorized_signatory_label')) {
            $table->removeColumn('authorized_signatory_label')->update();
        }
    }
}
