<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Models\InvoiceRepository;
use App\Models\SettingsRepository;

/** Local handoff only. A WhatsApp link has no delivery callback. */
final class InvoiceShareService
{
    public function __construct(
        private readonly InvoiceRepository $invoices = new InvoiceRepository(),
        private readonly SettingsRepository $settings = new SettingsRepository(),
        private readonly InvoicePdfService $pdf = new InvoicePdfService()
    ) {}

    public function options(): array
    {
        $prefs = $this->settings->getApplicationPreferences();
        return [
            'enabled' => (bool) $prefs['whatsapp_enabled'],
            'auto_popup' => (bool) $prefs['whatsapp_auto_popup'],
            'country_code' => (string) $prefs['whatsapp_country_code'],
            'template' => (string) $prefs['whatsapp_template'],
        ];
    }

    private function finalized(int $id): array
    {
        $invoice = $this->invoices->findById($id);
        if (!$invoice) {
            throw new NotFoundException('Invoice not found.');
        }
        if ($invoice['status'] !== 'finalized') {
            throw new ConflictException('Only finalized invoices can be shared.');
        }
        return $invoice;
    }

    private function requireEnabled(): void
    {
        if (!$this->options()['enabled']) {
            throw new ConflictException('WhatsApp sharing is disabled in Preferences.');
        }
    }

    public function prepare(int $id): array
    {
        $this->requireEnabled();
        $invoice = $this->finalized($id);
        $snapshot = json_decode((string) ($invoice['business_profile_snapshot'] ?? ''), true);
        $company = $snapshot['company_name'] ?? $this->settings->getBusinessProfile()['company_name'];
        $result = [
            'invoice' => array_intersect_key($invoice, array_flip([
                'id', 'invoice_number', 'invoice_date', 'customer_name_snapshot', 'customer_phone',
                'total_amount', 'paid_amount', 'balance_amount',
            ])),
            'business' => $company,
            'options' => $this->options(),
        ];
        // Never expose a local path or embed PDF data in a WhatsApp link.
        $result['filename'] = $this->pdf->generateAndStore($id)['filename'];
        return $result;
    }

    public function copyPdf(int $id): bool
    {
        $this->requireEnabled();
        $this->finalized($id);
        if (!WindowsInvoiceClipboard::available()) {
            return false;
        }
        // Regenerate from the selected sale. No client-provided filename or path is accepted.
        $pdf = $this->pdf->generateAndStore($id);
        return WindowsInvoiceClipboard::copy($pdf['path']);
    }
}
