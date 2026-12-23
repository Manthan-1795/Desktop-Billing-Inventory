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
        $dompdf->setPaper('A5', 'portrait');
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
        $snapshotRaw = $invoice['business_profile_snapshot'] ?? null;
        $snapshot = is_string($snapshotRaw) && $snapshotRaw !== '' ? json_decode($snapshotRaw, true) : null;
        $company = is_array($snapshot) && $snapshot !== [] ? $snapshot : $this->invoices->getCompanySettings();
        $invSettings = is_array($snapshot) && $snapshot !== [] ? $snapshot : $this->invoices->getInvoiceSettings();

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

        $showLogo = array_key_exists('show_invoice_logo', $company) ? (bool) (int) $company['show_invoice_logo'] : true;
        $showTagline = array_key_exists('show_tagline', $company) ? (bool) (int) $company['show_tagline'] : true;
        $showAddress = array_key_exists('show_business_address', $company) ? (bool) (int) $company['show_business_address'] : true;
        $showGstin = array_key_exists('show_gstin', $company) ? (bool) (int) $company['show_gstin'] : true;
        $showContact = array_key_exists('show_contact_details', $company) ? (bool) (int) $company['show_contact_details'] : true;

        $logoDataUri = $showLogo ? $this->resolveLogoDataUri($company['logo_path'] ?? null) : '';
        $amountWords = AmountInWords::toIndianRupees($invoice['total_amount']);

        $displayHeaderName = trim((string) ($company['invoice_header_name'] ?? '')) !== ''
            ? (string) $company['invoice_header_name']
            : ((string) ($company['company_name'] ?? 'SIMRAN COLLECTION'));
        $companyName = $esc($displayHeaderName);
        $companyMetaLines = [];
        if ($showTagline && !empty($company['tagline'])) {
            $companyMetaLines[] = '<div class="muted" style="font-style: italic;">' . $esc($company['tagline']) . '</div>';
        }
        $addressParts = array_filter([
            $company['address_line1'] ?? '',
            $company['address_line2'] ?? '',
            $company['city'] ?? '',
            $company['state_name'] ?? '',
            $company['pincode'] ?? '',
        ]);
        if ($addressParts !== [] && !empty($company['country']) && strcasecmp((string) $company['country'], 'India') !== 0) {
            $addressParts[] = $company['country'];
        }
        $companyAddress = trim(implode(', ', $addressParts));
        if ($showAddress && $companyAddress !== '') {
            $companyMetaLines[] = '<div class="muted">' . $esc($companyAddress) . '</div>';
        }
        if ($showGstin) {
            $gstStateParts = array_filter([
                !empty($company['gstin']) ? 'GSTIN: ' . $esc($company['gstin']) : '',
                !empty($company['state_code']) ? 'State Code: ' . $esc($company['state_code']) : '',
            ]);
            if ($gstStateParts !== []) {
                $companyMetaLines[] = '<div class="muted">' . implode(' | ', $gstStateParts) . '</div>';
            }
        }
        if ($showContact) {
            $contactParts = array_filter([
                !empty($company['phone']) ? 'Phone: ' . $esc($company['phone']) : '',
                !empty($company['email']) ? 'Email: ' . $esc($company['email']) : '',
                !empty($company['website']) ? $esc($company['website']) : '',
            ]);
            if ($contactParts !== []) {
                $companyMetaLines[] = '<div class="muted">' . implode(' | ', $contactParts) . '</div>';
            }
        }
        $companyMetaHtml = implode("\n        ", $companyMetaLines);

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
                . '<td class="item-col"><strong>' . $esc($item['product_name']) . '</strong><br><span class="muted">SKU: ' . $esc($item['sku']) . $variantLine . '</span></td>'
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
            ? ' &nbsp;|&nbsp; <strong>Due Date:</strong> ' . $esc($fmtDate($invoice['due_date']))
            : '';

        $balancePaise = (int) round(((float) ($invoice['balance_amount'] ?? 0)) * 100, 0, PHP_ROUND_HALF_UP);
        $balanceDueRow = $balancePaise > 0
            ? '<tr><td>Balance Due</td><td class="r">' . $fmt($invoice['balance_amount']) . '</td></tr>'
            : '';

        $signatoryCompanyName = $esc(trim((string) ($company['company_name'] ?? '')) !== '' ? (string) $company['company_name'] : $displayHeaderName);
        $signatoryLabelRaw = array_key_exists('authorized_signatory_label', $company)
            ? trim((string) ($company['authorized_signatory_label'] ?? ''))
            : 'Authorized Signatory';
        $signatoryLineHtml = $signatoryLabelRaw !== ''
            ? '<div class="signatory-line">' . $esc($signatoryLabelRaw) . '</div>'
            : '';
        $thankYouRaw = array_key_exists('footer_note', $invSettings)
            ? trim((string) ($invSettings['footer_note'] ?? ''))
            : 'Thank you for your business.';
        $thankYouHtml = $thankYouRaw !== ''
            ? '<div class="signatory-thanks">' . $esc($thankYouRaw) . '</div>'
            : '';

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Invoice {$esc($invoice['invoice_number'])}</title>
<style>
  @page { size: A5 portrait; margin: 7mm 7mm 22mm 7mm; }
  body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 7.8px; line-height: 1.18; color: #000000; background: #ffffff; margin: 0; }
  .page-border { position: fixed; top: -2mm; left: -2mm; width: 138mm; height: 200mm; border: 1px solid #000000; box-sizing: border-box; }
  .header { width: 100%; table-layout: fixed; border-bottom: 1px solid #000000; padding-bottom: 3px; margin-bottom: 4px; border-collapse: collapse; }
  .header td { vertical-align: top; }
  .title { font-size: 13.5px; font-weight: bold; color: #000000; text-align: right; line-height: 1.1; }
  .shop-name { font-size: 11.5px; font-weight: bold; color: #000000; line-height: 1.15; }
  .date-left { margin-top: 2px; font-size: 7.8px; color: #000000; }
  .muted { color: #000000; font-size: 6.8px; }
  .meta { width: 100%; table-layout: fixed; margin-bottom: 4px; border-collapse: collapse; }
  .meta td { vertical-align: top; width: 50%; padding: 2.5px 4px; border: 1px solid #000000; font-size: 7.3px; line-height: 1.16; background: #ffffff; word-wrap: break-word; overflow-wrap: break-word; }
  .items { width: 100%; table-layout: fixed; border-collapse: collapse; margin-bottom: 4px; }
  .items thead { display: table-header-group; }
  .items th { background: #ffffff; color: #000000; border: 1px solid #000000; padding: 2px 2.5px; font-size: 7px; font-weight: bold; text-align: left; }
  .items td { border: 1px solid #000000; padding: 1.5px 2.5px; vertical-align: top; font-size: 7.2px; line-height: 1.14; color: #000000; background: #ffffff; }
  .items td.item-col { word-wrap: break-word; overflow-wrap: break-word; }
  .items tr { page-break-inside: avoid; }
  .r { text-align: right; }
  .c { text-align: center; }
  .summary-wrap { width: 100%; table-layout: fixed; border-collapse: collapse; page-break-inside: avoid; border-top: 1px solid #000000; padding-top: 3px; }
  .summary-wrap td.left { width: 54%; vertical-align: top; padding: 3px 5px 0 0; }
  .summary-wrap td.right { width: 46%; vertical-align: top; padding-top: 3px; }
  .totals { width: 100%; border-collapse: collapse; }
  .totals td { padding: 1.5px 3.5px; border-bottom: 1px solid #000000; font-size: 7.2px; color: #000000; background: #ffffff; }
  .totals tr.grand td { border-top: 1.2px solid #000000; border-bottom: 1.2px solid #000000; font-weight: bold; font-size: 8.4px; color: #000000; background: #ffffff; }
  .box { border: 1px solid #000000; padding: 2.5px 4px; margin-bottom: 3px; font-size: 7px; line-height: 1.16; color: #000000; background: #ffffff; }
  .signatory-block { position: fixed; right: 0mm; bottom: -10.5mm; text-align: right; font-size: 7.5px; color: #000000; }
  .signatory-line { border-top: 1px solid #000000; display: inline-block; padding-top: 2px; min-width: 105px; }
  .signatory-thanks { position: fixed; left: -2mm; width: 138mm; bottom: -17mm; border-top: 1px solid #000000; padding: 3px 0; text-align: center; font-size: 7px; color: #000000; box-sizing: border-box; }
</style>
</head>
<body>
<div class="page-border"></div>
  <table class="header">
    <tr>
      <td style="width: 56%;">
        {$logoDataUri}
        <div class="shop-name">{$companyName}</div>
        {$companyMetaHtml}
        <div class="date-left">
          <strong>Date:</strong> {$esc($fmtDate($invoice['invoice_date']))}{$dueDateHtml}
        </div>
      </td>
      <td style="width: 44%;">
        <div class="title">TAX INVOICE</div>
        <div class="r" style="margin-top: 3px; font-size: 8px; line-height: 1.35;">
          <strong>Invoice #:</strong> {$esc($invoice['invoice_number'])}<br>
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
        <th style="width: 34%;">Item</th>
        <th class="c" style="width: 6%;">HSN</th>
        <th class="r" style="width: 10%;">Qty</th>
        <th class="r" style="width: 10%;">Rate</th>
        <th class="r" style="width: 9%;">Disc.</th>
        <th class="r" style="width: 9%;">Taxable</th>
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
          {$balanceDueRow}
        </table>
      </td>
    </tr>
  </table>

  <div class="signatory-block">
    <div style="margin-bottom: 10px;">For <strong>{$signatoryCompanyName}</strong></div>
    {$signatoryLineHtml}
  </div>
  {$thankYouHtml}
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
