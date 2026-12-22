<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use App\Exceptions\ValidationException;
use App\Models\ReportRepository;
use DateTimeImmutable;
use DateTimeZone;

final class ReportService
{
    private ReportRepository $repo;

    public function __construct(?ReportRepository $repo = null)
    {
        $this->repo = $repo ?? new ReportRepository();
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function resolveDateRange(?string $dateFrom, ?string $dateTo): array
    {
        $tz = new DateTimeZone(Env::get('APP_TIMEZONE', 'Asia/Kolkata'));
        $now = new DateTimeImmutable('now', $tz);
        $today = $now->format('Y-m-d');
        $monthStart = $now->modify('first day of this month')->format('Y-m-d');

        $from = $dateFrom ?: $monthStart;
        $to = $dateTo ?: $today;

        if ($from > $to) {
            throw new ValidationException([
                'date_from' => ['Start date must not be after end date.'],
            ]);
        }

        return [$from, $to];
    }

    public function salesReport(array $params): array
    {
        [$from, $to] = $this->resolveDateRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $groupBy = $params['group_by'] ?? 'day';
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 15)));
        $search = trim((string) ($params['search'] ?? ''));

        $rawSummary = $this->repo->getSalesSummary($from, $to);
        $inv = $rawSummary['invoices'];
        $ret = $rawSummary['returns'];

        $invCount = (int) ($inv['invoice_count'] ?? 0);
        $grossSales = $this->toPaise($inv['gross_sales'] ?? 0);
        $returnsTotal = $this->toPaise($ret['total_returns'] ?? 0);
        $netSales = $grossSales - $returnsTotal;
        $avgInvoice = $invCount > 0 ? (int) round($grossSales / $invCount, 0, PHP_ROUND_HALF_UP) : 0;

        return [
            'date_from' => $from,
            'date_to' => $to,
            'group_by' => $groupBy,
            'summary' => [
                'invoice_count' => $invCount,
                'gross_sales' => $this->fromPaise($grossSales),
                'total_discounts' => number_format((float) ($inv['total_discounts'] ?? 0), 2, '.', ''),
                'total_gst' => number_format((float) ($inv['total_gst'] ?? 0), 2, '.', ''),
                'sales_returns' => $this->fromPaise($returnsTotal),
                'net_sales' => $this->fromPaise($netSales),
                'average_invoice_value' => $this->fromPaise($avgInvoice),
            ],
            'trend' => $this->repo->getSalesTrend($from, $to, $groupBy),
            'by_customer' => $this->repo->getSalesByCustomer($from, $to, $search, $page, $perPage),
            'by_product' => $this->repo->getSalesByProduct($from, $to, $search, $page, $perPage),
        ];
    }

    public function purchasesReport(array $params): array
    {
        [$from, $to] = $this->resolveDateRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $groupBy = $params['group_by'] ?? 'day';
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 15)));
        $search = trim((string) ($params['search'] ?? ''));

        $raw = $this->repo->getPurchasesSummary($from, $to);
        $pur = $raw['purchases'];
        $ret = $raw['returns'];

        $gross = $this->toPaise($pur['gross_purchases'] ?? 0);
        $returnsTotal = $this->toPaise($ret['total_returns'] ?? 0);

        return [
            'date_from' => $from,
            'date_to' => $to,
            'group_by' => $groupBy,
            'summary' => [
                'purchase_count' => (int) ($pur['purchase_count'] ?? 0),
                'gross_purchases' => $this->fromPaise($gross),
                'total_gst' => number_format((float) ($pur['total_gst'] ?? 0), 2, '.', ''),
                'purchase_returns' => $this->fromPaise($returnsTotal),
                'net_purchases' => $this->fromPaise($gross - $returnsTotal),
            ],
            'trend' => $this->repo->getPurchasesTrend($from, $to, $groupBy),
            'by_supplier' => $this->repo->getPurchasesBySupplier($from, $to, $search, $page, $perPage),
            'by_product' => $this->repo->getPurchasesByProduct($from, $to, $search, $page, $perPage),
        ];
    }

    public function inventoryReport(array $params): array
    {
        $data = $this->repo->getInventoryReport($params);
        $data['valuation_basis'] = 'current_product_cost_price';
        $data['valuation_note'] = 'Stock valuation uses each product\'s current cost_price multiplied by current_stock (historical FIFO/LIFO cost layers are not tracked in the current schema).';
        return $data;
    }

    public function profitLossReport(array $params): array
    {
        [$from, $to] = $this->resolveDateRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $raw = $this->repo->getProfitAndLossData($from, $to);

        $salesExGst = $this->toPaise($raw['sales']['sales_ex_gst'] ?? 0);
        $returnsExGst = $this->toPaise($raw['returns']['returns_ex_gst'] ?? 0);
        $netRevenue = $salesExGst - $returnsExGst;

        $soldCost = $this->toPaise($raw['sold_cost'] ?? 0);
        $retCost = $this->toPaise($raw['returned_cost'] ?? 0);
        $estCogs = max(0, $soldCost - $retCost);

        $estGrossProfit = $netRevenue - $estCogs;
        $operatingExpenses = $this->toPaise($raw['expenses']['expenses_ex_gst'] ?? 0);
        $estNetProfit = $estGrossProfit - $operatingExpenses;

        return [
            'date_from' => $from,
            'date_to' => $to,
            'actual' => [
                'sales_revenue_ex_gst' => $this->fromPaise($salesExGst),
                'sales_returns_ex_gst' => $this->fromPaise($returnsExGst),
                'net_sales_revenue' => $this->fromPaise($netRevenue),
                'operating_expenses' => $this->fromPaise($operatingExpenses),
            ],
            'estimated' => [
                'is_estimated' => true,
                'cogs_basis' => 'current_product_cost_price',
                'estimated_cogs' => $this->fromPaise($estCogs),
                'estimated_gross_profit' => $this->fromPaise($estGrossProfit),
                'estimated_net_profit' => $this->fromPaise($estNetProfit),
                'limitation_note' => 'COGS, Gross Profit, and Net Profit are estimates based on current products.cost_price because invoice_items does not snapshot historical unit_cost at the time of sale.',
            ],
        ];
    }

    public function gstReport(array $params): array
    {
        [$from, $to] = $this->resolveDateRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $raw = $this->repo->getGstSummary($from, $to);

        $outCgst = $this->toPaise($raw['sales_totals']['cgst_amount'] ?? 0) - $this->toPaise($raw['sales_returns']['cgst_amount'] ?? 0);
        $outSgst = $this->toPaise($raw['sales_totals']['sgst_amount'] ?? 0) - $this->toPaise($raw['sales_returns']['sgst_amount'] ?? 0);
        $outIgst = $this->toPaise($raw['sales_totals']['igst_amount'] ?? 0) - $this->toPaise($raw['sales_returns']['igst_amount'] ?? 0);

        $inCgst = $this->toPaise($raw['purchase_totals']['cgst_amount'] ?? 0) - $this->toPaise($raw['purchase_returns']['cgst_amount'] ?? 0);
        $inSgst = $this->toPaise($raw['purchase_totals']['sgst_amount'] ?? 0) - $this->toPaise($raw['purchase_returns']['sgst_amount'] ?? 0);
        $inIgst = $this->toPaise($raw['purchase_totals']['igst_amount'] ?? 0) - $this->toPaise($raw['purchase_returns']['igst_amount'] ?? 0);

        return [
            'date_from' => $from,
            'date_to' => $to,
            'sales_by_tax_type' => $raw['sales_by_tax_type'],
            'output_gst' => [
                'gross_sales' => $raw['sales_totals'],
                'sales_returns' => $raw['sales_returns'],
                'net_cgst' => $this->fromPaise($outCgst),
                'net_sgst' => $this->fromPaise($outSgst),
                'net_igst' => $this->fromPaise($outIgst),
                'net_total_gst' => $this->fromPaise($outCgst + $outSgst + $outIgst),
            ],
            'input_gst' => [
                'gross_purchases' => $raw['purchase_totals'],
                'purchase_returns' => $raw['purchase_returns'],
                'net_cgst' => $this->fromPaise($inCgst),
                'net_sgst' => $this->fromPaise($inSgst),
                'net_igst' => $this->fromPaise($inIgst),
                'net_total_gst' => $this->fromPaise($inCgst + $inSgst + $inIgst),
            ],
            'net_gst_payable_estimate' => $this->fromPaise(($outCgst + $outSgst + $outIgst) - ($inCgst + $inSgst + $inIgst)),
        ];
    }

    public function customerOutstandingReport(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 15)));
        $search = trim((string) ($params['search'] ?? ''));

        return $this->repo->getCustomerOutstanding($search, $page, $perPage);
    }

    public function supplierOutstandingReport(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 15)));
        $search = trim((string) ($params['search'] ?? ''));

        return $this->repo->getSupplierOutstanding($search, $page, $perPage);
    }

    public function expensesReport(array $params): array
    {
        [$from, $to] = $this->resolveDateRange($params['date_from'] ?? null, $params['date_to'] ?? null);
        $groupBy = $params['group_by'] ?? 'day';
        $catId = !empty($params['expense_category_id']) ? (int) $params['expense_category_id'] : null;

        $data = $this->repo->getExpensesReport($from, $to, $groupBy, $catId);
        $data['date_from'] = $from;
        $data['date_to'] = $to;
        return $data;
    }

    private function toPaise(string|float|int $val): int
    {
        return (int) round(((float) $val) * 100, 0, PHP_ROUND_HALF_UP);
    }

    private function fromPaise(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs = abs($paise);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }
}
