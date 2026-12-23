<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class ExtendBusinessProfileAndInvoiceSnapshot extends AbstractMigration
{
    public function up(): void
    {
        $companyTable = $this->table('company_settings');
        if (!$companyTable->hasColumn('tagline')) {
            $companyTable->addColumn('tagline', 'string', ['limit' => 200, 'null' => true, 'after' => 'company_name']);
        }
        if (!$companyTable->hasColumn('country')) {
            $companyTable->addColumn('country', 'string', ['limit' => 100, 'null' => true, 'default' => 'India', 'after' => 'pincode']);
        }
        if (!$companyTable->hasColumn('invoice_header_name')) {
            $companyTable->addColumn('invoice_header_name', 'string', ['limit' => 150, 'null' => true, 'after' => 'tagline']);
        }
        if (!$companyTable->hasColumn('barcode_footer_text')) {
            $companyTable->addColumn('barcode_footer_text', 'string', ['limit' => 120, 'null' => true, 'default' => 'SIMRAN COLLECTION', 'after' => 'invoice_header_name']);
        }
        if (!$companyTable->hasColumn('show_barcode_footer')) {
            $companyTable->addColumn('show_barcode_footer', 'boolean', ['default' => true, 'null' => false, 'after' => 'barcode_footer_text']);
        }
        if (!$companyTable->hasColumn('show_invoice_logo')) {
            $companyTable->addColumn('show_invoice_logo', 'boolean', ['default' => true, 'null' => false, 'after' => 'show_barcode_footer']);
        }
        if (!$companyTable->hasColumn('show_business_address')) {
            $companyTable->addColumn('show_business_address', 'boolean', ['default' => true, 'null' => false, 'after' => 'show_invoice_logo']);
        }
        if (!$companyTable->hasColumn('show_contact_details')) {
            $companyTable->addColumn('show_contact_details', 'boolean', ['default' => true, 'null' => false, 'after' => 'show_business_address']);
        }
        if (!$companyTable->hasColumn('show_gstin')) {
            $companyTable->addColumn('show_gstin', 'boolean', ['default' => true, 'null' => false, 'after' => 'show_contact_details']);
        }
        if (!$companyTable->hasColumn('show_tagline')) {
            $companyTable->addColumn('show_tagline', 'boolean', ['default' => true, 'null' => false, 'after' => 'show_gstin']);
        }
        $companyTable->update();

        // Backfill defaults for existing rows if null
        $this->execute("UPDATE company_settings SET country = 'India' WHERE country IS NULL OR country = ''");
        $this->execute("UPDATE company_settings SET barcode_footer_text = 'SIMRAN COLLECTION' WHERE barcode_footer_text IS NULL");

        $invoicesTable = $this->table('invoices');
        if (!$invoicesTable->hasColumn('business_profile_snapshot')) {
            $invoicesTable
                ->addColumn('business_profile_snapshot', 'text', ['null' => true, 'after' => 'notes'])
                ->update();
        }
    }

    public function down(): void
    {
        $invoicesTable = $this->table('invoices');
        if ($invoicesTable->hasColumn('business_profile_snapshot')) {
            $invoicesTable->removeColumn('business_profile_snapshot')->update();
        }

        $companyTable = $this->table('company_settings');
        foreach ([
            'show_tagline',
            'show_gstin',
            'show_contact_details',
            'show_business_address',
            'show_invoice_logo',
            'show_barcode_footer',
            'barcode_footer_text',
            'invoice_header_name',
            'country',
            'tagline',
        ] as $column) {
            if ($companyTable->hasColumn($column)) {
                $companyTable->removeColumn($column);
            }
        }
        $companyTable->update();
    }
}
