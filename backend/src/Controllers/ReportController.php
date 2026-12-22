<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\BadRequestException;
use App\Http\Request;
use App\Services\InvoicePdfService;
use App\Services\JsonResponse;
use App\Services\ReportService;
use App\Validators\Validator;
use Dompdf\Dompdf;
use Dompdf\Options;

final class ReportController
{
    private ReportService $service;

    public function __construct(?ReportService $service = null)
    {
        $this->service = $service ?? new ReportService();
    }

    public function sales(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'group_by' => 'nullable|in:day,week,month',
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
        ]);
        JsonResponse::success('Sales report retrieved.', $this->service->salesReport($q));
    }

    public function purchases(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'group_by' => 'nullable|in:day,week,month',
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
        ]);
        JsonResponse::success('Purchase report retrieved.', $this->service->purchasesReport($q));
    }

    public function inventory(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'category_id' => 'nullable|integer|min_value:1',
            'search' => 'nullable|string|max:120',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
        ]);
        if (!empty($q['date_from']) && !empty($q['date_to']) && $q['date_from'] > $q['date_to']) {
            $this->service->resolveDateRange($q['date_from'], $q['date_to']);
        }
        JsonResponse::success('Inventory report retrieved.', $this->service->inventoryReport($q));
    }

    public function profitLoss(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
        ]);
        JsonResponse::success('Profit and loss report retrieved.', $this->service->profitLossReport($q));
    }

    public function gst(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
        ]);
        JsonResponse::success('GST report retrieved.', $this->service->gstReport($q));
    }

    public function customerOutstanding(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
        ]);
        JsonResponse::success('Customer outstanding report retrieved.', $this->service->customerOutstandingReport($q));
    }

    public function supplierOutstanding(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
        ]);
        JsonResponse::success('Supplier outstanding report retrieved.', $this->service->supplierOutstandingReport($q));
    }

    public function expenses(Request $request): void
    {
        $q = Validator::validate($request->allQuery(), [
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'group_by' => 'nullable|in:day,month',
            'expense_category_id' => 'nullable|integer|min_value:1',
        ]);
        JsonResponse::success('Expense report retrieved.', $this->service->expensesReport($q));
    }

    public function exportPdf(Request $request): void
    {
        $type = (string) $request->param('type');
        $q = Validator::validate($request->allQuery(), [
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'group_by' => 'nullable|in:day,week,month',
        ]);

        $data = match ($type) {
            'sales' => $this->service->salesReport($q),
            'purchases' => $this->service->purchasesReport($q),
            'inventory' => $this->service->inventoryReport($q),
            'profit-loss' => $this->service->profitLossReport($q),
            'gst' => $this->service->gstReport($q),
            'customer-outstanding' => $this->service->customerOutstandingReport($q),
            'supplier-outstanding' => $this->service->supplierOutstandingReport($q),
            'expenses' => $this->service->expensesReport($q),
            default => throw new BadRequestException('Unsupported report type.'),
        };

        $html = $this->renderReportSummaryHtml($type, $data);

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $bytes = $dompdf->output();
        $filename = InvoicePdfService::sanitizeFilename('report-' . $type . '-' . gmdate('Ymd')) . '.pdf';

        if (!headers_sent()) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($bytes));
        }
        echo $bytes;
    }

    private function renderReportSummaryHtml(string $type, array $data): string
    {
        $esc = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $fmtDate = static function (mixed $v): string {
            $str = trim((string) ($v ?? ''));
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $str, $m) === 1) {
                return $m[3] . '/' . $m[2] . '/' . $m[1];
            }
            return $str;
        };
        $title = ucwords(str_replace('-', ' ', $type)) . ' Report';
        $period = isset($data['date_from'], $data['date_to'])
            ? $esc($fmtDate($data['date_from'])) . ' to ' . $esc($fmtDate($data['date_to']))
            : 'As of ' . gmdate('d/m/Y');

        $rows = '';
        $summaryBlock = $data['summary'] ?? ($data['actual'] ?? []);
        foreach ($summaryBlock as $k => $v) {
            $label = ucwords(str_replace('_', ' ', (string) $k));
            $rows .= '<tr><td>' . $esc($label) . '</td><td class="r">' . $esc(is_scalar($v) ? $v : json_encode($v)) . '</td></tr>';
        }
        if (isset($data['estimated'])) {
            foreach ($data['estimated'] as $k => $v) {
                if ($k === 'is_estimated' || $k === 'limitation_note') {
                    continue;
                }
                $label = ucwords(str_replace('_', ' ', (string) $k));
                $rows .= '<tr><td>' . $esc($label) . '</td><td class="r">' . $esc($v) . '</td></tr>';
            }
        }

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
  @page { size: A4; margin: 16mm; }
  body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 11px; color: #0f172a; }
  h1 { font-size: 18px; margin: 0 0 4px 0; color: #1d4ed8; }
  .muted { color: #64748b; font-size: 10px; margin-bottom: 14px; }
  table { width: 100%; border-collapse: collapse; margin-top: 10px; }
  th, td { border: 1px solid #cbd5e1; padding: 7px 8px; text-align: left; }
  th { background: #f1f5f9; }
  .r { text-align: right; font-weight: bold; }
</style>
</head>
<body>
  <h1>{$esc($title)}</h1>
  <div class="muted">Period: {$period} | Generated offline: {$esc(gmdate('d/m/Y H:i'))} UTC</div>
  <table>
    <thead><tr><th>Metric</th><th class="r">Value</th></tr></thead>
    <tbody>{$rows}</tbody>
  </table>
</body>
</html>
HTML;
    }
}
