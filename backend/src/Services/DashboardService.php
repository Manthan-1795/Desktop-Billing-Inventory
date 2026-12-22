<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DashboardRepository;
use DateInterval;
use DatePeriod;
use DateTimeImmutable;

final class DashboardService
{
    public const VALID_RANGES = ['7d', '30d', 'month', 'year'];

    private DashboardRepository $repository;

    public function __construct(?DashboardRepository $repository = null)
    {
        $this->repository = $repository ?? new DashboardRepository();
    }

    /**
     * @return array<string, mixed>
     */
    public function getDashboardData(string $range = '7d', ?DateTimeImmutable $referenceDate = null): array
    {
        $now = $referenceDate ?? new DateTimeImmutable('today');
        $today = $now->format('Y-m-d');
        $monthStart = $now->modify('first day of this month')->format('Y-m-d');
        $monthEnd = $now->modify('last day of this month')->format('Y-m-d');

        $salesSummary = $this->repository->getSalesSummary($today, $monthStart, $monthEnd);
        $monthPurchases = $this->repository->getMonthPurchasesTotal($monthStart, $monthEnd);
        $customerReceivables = $this->repository->getCustomerReceivables();
        $supplierPayables = $this->repository->getSupplierPayables();

        $salesTrend = $this->buildSalesTrend($range, $now);
        $inventorySummary = (new InventoryService())->getSummary();
        $lowStock = array_slice($inventorySummary['alerts'] ?? [], 0, 10);
        $recentSales = $this->repository->getRecentSales(5);
        $recentPurchases = $this->repository->getRecentPurchases(5);

        return [
            'currency' => [
                'code' => 'INR',
                'symbol' => '₹',
                'locale' => 'en-IN',
            ],
            'range' => $range,
            'summary' => [
                'today_sales' => $salesSummary['today_sales'],
                'today_invoice_count' => $salesSummary['today_invoice_count'],
                'month_sales' => $salesSummary['month_sales'],
                'month_purchases' => $monthPurchases,
                'customer_receivables' => $customerReceivables,
                'supplier_payables' => $supplierPayables,
                'low_stock_variant_count' => $inventorySummary['metrics']['low_stock_count'] ?? 0,
                'out_of_stock_variant_count' => $inventorySummary['metrics']['out_of_stock_count'] ?? 0,
            ],
            'sales_trend' => $salesTrend,
            'low_stock_products' => $lowStock,
            'recent_sales' => $recentSales,
            'recent_purchases' => $recentPurchases,
        ];
    }

    /**
     * @return list<array{date: string, label: string, total_sales: float, invoice_count: int}>
     */
    private function buildSalesTrend(string $range, DateTimeImmutable $now): array
    {
        if ($range === 'year') {
            $yearStart = $now->setDate((int) $now->format('Y'), 1, 1);
            $yearEnd = $now->setDate((int) $now->format('Y'), 12, 31);
            $rows = $this->repository->getMonthlySalesTrend(
                $yearStart->format('Y-m-d'),
                $yearEnd->format('Y-m-d')
            );
            $indexed = [];
            foreach ($rows as $r) {
                $indexed[$r['period_key']] = $r;
            }

            $series = [];
            for ($m = 1; $m <= 12; $m++) {
                $dt = $now->setDate((int) $now->format('Y'), $m, 1);
                $key = $dt->format('Y-m');
                $match = $indexed[$key] ?? null;
                $series[] = [
                    'date' => $key,
                    'label' => $dt->format('M Y'),
                    'total_sales' => $match !== null ? (float) $match['total_sales'] : 0.0,
                    'invoice_count' => $match !== null ? (int) $match['invoice_count'] : 0,
                ];
            }
            return $series;
        }

        $startDate = match ($range) {
            '30d' => $now->modify('-29 days'),
            'month' => $now->modify('first day of this month'),
            default => $now->modify('-6 days'),
        };
        $endDate = $now;

        $rows = $this->repository->getDailySalesTrend(
            $startDate->format('Y-m-d'),
            $endDate->format('Y-m-d')
        );
        $indexed = [];
        foreach ($rows as $r) {
            $indexed[$r['period_key']] = $r;
        }

        $period = new DatePeriod(
            $startDate,
            new DateInterval('P1D'),
            $endDate->modify('+1 day')
        );

        $series = [];
        foreach ($period as $dt) {
            $key = $dt->format('Y-m-d');
            $match = $indexed[$key] ?? null;
            $series[] = [
                'date' => $key,
                'label' => $dt->format('d M'),
                'total_sales' => $match !== null ? (float) $match['total_sales'] : 0.0,
                'invoice_count' => $match !== null ? (int) $match['invoice_count'] : 0,
            ];
        }

        return $series;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function formatLowStock(array $rows): array
    {
        return array_map(static function (array $row): array {
            $current = (float) $row['current_stock'];
            return [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'sku' => (string) $row['sku'],
                'current_stock' => (string) $row['current_stock'],
                'min_stock_level' => (string) $row['min_stock_level'],
                'unit_short_name' => (string) $row['unit_short_name'],
                'stock_status' => $current <= 0 ? 'out_of_stock' : 'low_stock',
            ];
        }, $rows);
    }
}
