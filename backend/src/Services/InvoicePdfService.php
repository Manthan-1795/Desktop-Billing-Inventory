<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use App\Exceptions\BadRequestException;
use App\Exceptions\NotFoundException;
use App\Helpers\AmountInWords;
use App\Models\InvoiceRepository;
use Dompdf\Dompdf;
use Dompdf\Options;

final class InvoicePdfService
{
    private InvoiceRepository $invoices;

    public function __construct(?InvoiceRepository $invoices = null)
    {
        $this->invoices = $invoices ?? new InvoiceRepository();
    }

    public static function getStorageDirectory(): string
    {
        $configured = trim(Env::get('APP_PDF_DIR', ''));
        if ($configured !== '') {
            return $configured;
        }

        $appData = getenv('APPDATA');
        if (is_string($appData) && $appData !== '') {
            return rtrim($appData, '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'invoices';
        }

        return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'invoices';
    }

    /**
     * @return array{path: string, filename: string, bytes: string}
     */
    public function generateAndStore(int $invoiceId): array
    {
        $invoice = $this->invoices->findById($invoiceId);
        if ($invoice === null) {
            throw new NotFoundException('Invoice not found.');
        }

        $html = $this->renderHtml($invoiceId);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $pdfBytes = $dompdf->output();
        $safeNumber = self::sanitizeFilename((string) $invoice['invoice_number']);
        $filename = $safeNumber . '.pdf';

        $dir = self::getStorageDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BadRequestException('Unable to create invoice PDF storage directory.');
        }

        $realDir = realpath($dir);
        if ($realDir === false) {
            throw new BadRequestException('Invalid PDF storage directory.');
        }

        $targetPath = $realDir . DIRECTORY_SEPARATOR . $filename;
        if (!str_starts_with($targetPath, $realDir . DIRECTORY_SEPARATOR)) {
            throw new BadRequestException('Invalid PDF target path.');
        }

        file_put_contents($targetPath, $pdfBytes, LOCK_EX);

        return [
            'path' => $targetPath,
            'filename' => $filename,
            'bytes' => $pdfBytes,
        ];
    }

    public static function sanitizeFilename(string $raw): string
    {
        $clean = preg_replace('/[^A-Za-z0-9\-_]/', '_', $raw) ?? 'invoice';
        $clean = trim($clean, '._-');
        return $clean !== '' ? $clean : 'invoice';
    }

    public function renderHtml(int $invoiceId): string
    {
        $invoice = $this->invoices->findById($invoiceId);
        if ($invoice === null) {
            throw new NotFoundException('Invoice not found.');
        }

        $items = $this->invoices->getItems($invoiceId);
        $payments = array_values(array_filter(
            $this->invoices->getPayments($invoiceId),
            static fn (array $p): bool => ($p['status'] ?? '') === 'completed'
        ));
        $company = $this->invoices->getCompanySettings();
        $invSettings = $this->invoices->getInvoiceSettings();

        $esc = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $fmt = static fn (mixed $v): string => '₹' . number_format((float) ($v ?? 0), 2, '.', ',');
        $fmtDate = static function (mixed $v): string {
            $str = trim((string) ($v ?? ''));
            if ($str === '') {
                return '—';
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $str, $m) === 1) {
                return $m[3] . '/' . $m[2] . '/' . $m[1];
            }
            return $str;
        };

        $logoDataUri = $this->resolveLogoDataUri($company['logo_path'] ?? null);
        $amountWords = AmountInWords::toIndianRupees($invoice['total_amount']);

        $companyName = $esc($company['company_name'] ?? 'My Business');
        $companyAddress = trim(implode(', ', array_filter([
            $company['address_line1'] ?? '',
            $company['address_line2'] ?? '',
            $company['city'] ?? '',
            $company['state_name'] ?? '',
            $company['pincode'] ?? '',
        ])));

        $rowsHtml = '';
        foreach ($items as $idx => $item) {
            $gstLabel = $item['tax_type'] === 'taxable' ? number_format((float) $item['gst_rate'], 2) . '%' : strtoupper((string) $item['tax_type']);
            $taxAmt = (float) $item['cgst_amount'] + (float) $item['sgst_amount'] + (float) $item['igst_amount'];
            $variantParts = [];
            if (!empty($item['size_snapshot']) && $item['size_snapshot'] !== 'Default') {
                $variantParts[] = 'Size: ' . $esc($item['size_snapshot']);
            }
            if (!empty($item['colour_snapshot']) && $item['colour_snapshot'] !== 'Default') {
                $variantParts[] = 'Colour: ' . $esc($item['colour_snapshot']);
            }
            $variantLine = $variantParts !== [] ? ' | ' . implode(' | ', $variantParts) : '';
            $rowsHtml .= '<tr>'
                . '<td class="c">' . ($idx + 1) . '</td>'
                . '<td><strong>' . $esc($item['product_name']) . '</strong><br><span class="muted">SKU: ' . $esc($item['sku']) . $variantLine . '</span></td>'
                . '<td class="c">' . $esc($item['hsn_code'] ?: '—') . '</td>'
                . '<td class="r">' . (int) round((float) $item['quantity']) . ' ' . $esc($item['unit_short_name']) . '</td>'
                . '<td class="r">' . $fmt($item['unit_price']) . '</td>'
                . '<td class="r">' . $fmt($item['discount_amount']) . '</td>'
                . '<td class="r">' . $fmt($item['taxable_amount']) . '</td>'
                . '<td class="r">' . $esc($gstLabel) . '<br><span class="muted">' . $fmt($taxAmt) . '</span></td>'
                . '<td class="r"><strong>' . $fmt($item['line_total']) . '</strong></td>'
                . '</tr>';
        }

        $taxRows = $invoice['supply_type'] === 'inter_state'
            ? '<tr><td>IGST</td><td class="r">' . $fmt($invoice['igst_amount']) . '</td></tr>'
            : '<tr><td>CGST</td><td class="r">' . $fmt($invoice['cgst_amount']) . '</td></tr>'
              . '<tr><td>SGST</td><td class="r">' . $fmt($invoice['sgst_amount']) . '</td></tr>';

        $bankHtml = '';
        if (!empty($invSettings['bank_name']) || !empty($invSettings['upi_id'])) {
            $bankHtml = '<div class="box"><strong>Bank / Payment Details</strong><br>'
                . (!empty($invSettings['bank_name']) ? 'Bank: ' . $esc($invSettings['bank_name']) . '<br>' : '')
                . (!empty($invSettings['bank_account_number']) ? 'A/C: ' . $esc($invSettings['bank_account_number']) . '<br>' : '')
                . (!empty($invSettings['bank_ifsc']) ? 'IFSC: ' . $esc($invSettings['bank_ifsc']) . '<br>' : '')
                . (!empty($invSettings['upi_id']) ? 'UPI: ' . $esc($invSettings['upi_id']) : '')
                . '</div>';
        }

        $termsHtml = !empty($invSettings['terms_and_conditions'])
            ? '<div class="box"><strong>Terms &amp; Conditions</strong><br>' . nl2br($esc($invSettings['terms_and_conditions'])) . '</div>'
            : '';

        $methodLabels = [
            'cash' => 'Cash',
            'upi' => 'UPI',
            'card' => 'Card',
            'bank_transfer' => 'Bank Transfer',
            'cheque' => 'Cheque',
            'other' => 'Other',
        ];
        $paymentMethodsList = [];
        $paymentLinesHtml = '';
        foreach ($payments as $p) {
            $mLabel = $methodLabels[$p['payment_method'] ?? ''] ?? ucfirst((string) ($p['payment_method'] ?? 'Other'));
            $paymentMethodsList[$mLabel] = true;
            $refStr = !empty($p['reference_number']) ? ' (Ref: ' . $esc($p['reference_number']) . ')' : '';
            $paymentLinesHtml .= '<div>' . $esc($fmtDate($p['payment_date'])) . ' · <strong>' . $esc($mLabel) . '</strong> · ' . $fmt($p['amount']) . $refStr . '</div>';
        }
        $paymentMethodSummary = $paymentMethodsList !== []
            ? implode(', ', array_keys($paymentMethodsList))
            : 'Unpaid';
        $paymentHistoryBox = $paymentLinesHtml !== ''
            ? '<div class="box"><strong>Payments Received</strong><br>' . $paymentLinesHtml . '</div>'
            : '';
        $dueDateHtml = !empty($invoice['due_date'])
            ? '<strong>Due Date:</strong> ' . $esc($fmtDate($invoice['due_date'])) . '<br>'
            : '';

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Invoice {$esc($invoice['invoice_number'])}</title>
<style>
  @page { size: A4; margin: 14mm; }
  body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 11px; color: #0f172a; margin: 0; }
  .header { width: 100%; border-bottom: 2px solid #1e293b; padding-bottom: 10px; margin-bottom: 14px; }
  .header td { vertical-align: top; }
  .title { font-size: 20px; font-weight: bold; color: #1d4ed8; text-align: right; }
  .muted { color: #64748b; font-size: 10px; }
  .meta { width: 100%; margin-bottom: 14px; border-collapse: collapse; }
  .meta td { vertical-align: top; width: 50%; padding: 6px; border: 1px solid #cbd5e1; }
  .items { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
  .items th { background: #f1f5f9; border: 1px solid #cbd5e1; padding: 6px 5px; font-size: 10px; text-align: left; }
  .items td { border: 1px solid #cbd5e1; padding: 6px 5px; vertical-align: top; }
  .r { text-align: right; }
  .c { text-align: center; }
  .summary-wrap { width: 100%; border-collapse: collapse; }
  .summary-wrap td.left { width: 58%; vertical-align: top; padding-right: 12px; }
  .summary-wrap td.right { width: 42%; vertical-align: top; }
  .totals { width: 100%; border-collapse: collapse; }
  .totals td { padding: 5px 6px; border-bottom: 1px solid #e2e8f0; }
  .totals tr.grand td { border-top: 2px solid #1e293b; border-bottom: 2px solid #1e293b; font-weight: bold; font-size: 13px; background: #f8fafc; }
  .box { border: 1px solid #cbd5e1; padding: 8px; margin-bottom: 8px; border-radius: 4px; font-size: 10px; }
  .footer { margin-top: 18px; text-align: center; font-size: 10px; color: #64748b; }
</style>
</head>
<body>
  <table class="header">
    <tr>
      <td style="width: 60%;">
        {$logoDataUri}
        <div style="font-size: 16px; font-weight: bold;">{$companyName}</div>
        <div class="muted">{$esc($companyAddress)}</div>
        <div class="muted">
          GSTIN: {$esc($company['gstin'] ?? 'N/A')} | State Code: {$esc($company['state_code'] ?? 'N/A')}
        </div>
        <div class="muted">Phone: {$esc($company['phone'] ?? 'N/A')} | Email: {$esc($company['email'] ?? 'N/A')}</div>
      </td>
      <td style="width: 40%;">
        <div class="title">TAX INVOICE</div>
        <div class="r" style="margin-top: 6px;">
          <strong>Invoice #:</strong> {$esc($invoice['invoice_number'])}<br>
          <strong>Date:</strong> {$esc($fmtDate($invoice['invoice_date']))}<br>
          {$dueDateHtml}
          <strong>Status:</strong> {$esc(strtoupper((string) $invoice['status']))} ({$esc(strtoupper((string) ($invoice['payment_status'] ?? 'unpaid')))})<br>
          <strong>Payment Mode:</strong> {$esc($paymentMethodSummary)}<br>
          <strong>Supply:</strong> {$esc($invoice['supply_type'] === 'inter_state' ? 'Inter-State (IGST)' : 'Intra-State (CGST+SGST)')}
        </div>
      </td>
    </tr>
  </table>

  <table class="meta">
    <tr>
      <td>
        <strong>Billed To:</strong><br>
        <strong>{$esc($invoice['customer_name_snapshot'])}</strong><br>
        <span class="muted">GSTIN: {$esc($invoice['customer_gstin_snapshot'] ?: 'Unregistered')} | State Code: {$esc($invoice['customer_state_code_snapshot'] ?: 'N/A')}</span><br>
        <span class="muted">{$esc($invoice['customer_billing_address'] ?? '')}</span>
      </td>
      <td>
        <strong>Shipping / Contact:</strong><br>
        <span class="muted">{$esc($invoice['customer_shipping_address'] ?: ($invoice['customer_billing_address'] ?? 'Same as billing address'))}</span><br>
        <span class="muted">Phone: {$esc($invoice['customer_phone'] ?? 'N/A')}</span>
      </td>
    </tr>
  </table>

  <table class="items">
    <thead>
      <tr>
        <th class="c" style="width: 4%;">#</th>
        <th style="width: 28%;">Item</th>
        <th class="c" style="width: 9%;">HSN</th>
        <th class="r" style="width: 11%;">Qty</th>
        <th class="r" style="width: 11%;">Rate</th>
        <th class="r" style="width: 9%;">Disc.</th>
        <th class="r" style="width: 10%;">Taxable</th>
        <th class="r" style="width: 8%;">GST</th>
        <th class="r" style="width: 10%;">Total</th>
      </tr>
    </thead>
    <tbody>
      {$rowsHtml}
    </tbody>
  </table>

  <table class="summary-wrap">
    <tr>
      <td class="left">
        <div class="box">
          <strong>Amount in Words:</strong><br>
          {$esc($amountWords)}
        </div>
        {$paymentHistoryBox}
        {$bankHtml}
        {$termsHtml}
      </td>
      <td class="right">
        <table class="totals">
          <tr><td>Subtotal</td><td class="r">{$fmt($invoice['subtotal'])}</td></tr>
          <tr><td>Discount</td><td class="r">-{$fmt($invoice['discount_amount'])}</td></tr>
          <tr><td>Taxable Value</td><td class="r">{$fmt($invoice['taxable_amount'])}</td></tr>
          {$taxRows}
          <tr><td>Round Off</td><td class="r">{$fmt($invoice['round_off'])}</td></tr>
          <tr class="grand"><td>Grand Total</td><td class="r">{$fmt($invoice['total_amount'])}</td></tr>
          <tr><td>Paid ({$esc($paymentMethodSummary)})</td><td class="r">{$fmt($invoice['paid_amount'])}</td></tr>
          <tr><td>Balance Due</td><td class="r">{$fmt($invoice['balance_amount'])}</td></tr>
        </table>
        <div style="margin-top: 26px; text-align: right; font-size: 10px;">
          <div style="margin-bottom: 24px;">For <strong>{$companyName}</strong></div>
          <div style="border-top: 1px solid #94a3b8; display: inline-block; padding-top: 3px; min-width: 140px;">Authorized Signatory</div>
        </div>
      </td>
    </tr>
  </table>

  <div class="footer">{$esc($invSettings['footer_note'] ?? 'Thank you for your business.')}</div>
</body>
</html>
HTML;
    }

    private function resolveLogoDataUri(?string $logoPath): string
    {
        if (!is_string($logoPath) || trim($logoPath) === '') {
            return '';
        }
        $real = realpath($logoPath);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            return '';
        }
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => '',
        };
        if ($mime === '') {
            return '';
        }
        $bytes = @file_get_contents($real);
        if ($bytes === false) {
            return '';
        }
        return '<img src="data:' . $mime . ';base64,' . base64_encode($bytes) . '" style="max-height: 44px; margin-bottom: 4px;" alt="Logo"><br>';
    }
}
