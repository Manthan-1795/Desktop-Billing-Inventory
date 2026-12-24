<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateInvoiceWhatsappShares extends AbstractMigration
{
    public function change(): void
    {
        // A legacy SQL restore can leave the newer, empty table in place.
        if ($this->isMigratingUp() && $this->hasTable('invoice_whatsapp_shares')) {
            return;
        }
        $this->table('invoice_whatsapp_shares')
            ->addColumn('invoice_id', 'integer', ['signed' => false])
            ->addColumn('phone', 'string', ['limit' => 15])
            ->addColumn('status', 'enum', ['values' => ['pending', 'sent', 'failed'], 'default' => 'pending'])
            ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['invoice_id', 'id'])
            ->addForeignKey('invoice_id', 'invoices', 'id', ['delete' => 'CASCADE'])
            ->create();
    }
}
