<?php

declare(strict_types=1);

namespace App\Models;

final class DashboardRepository extends BaseRepository
{
    /**
     * @return array{today_sales: string, today_invoice_count: int, month_sales: string}
     */
    public function getSalesSummary(string $today, string $monthStart, string $monthEnd): array
    {
        $row = $this->fetchOne(
            "SELECT
                COALESCE(SUM(CASE WHEN invoice_date = :today THEN total_amount ELSE 0 END), 0.00) AS today_sales,
                COALESCE(SUM(CASE WHEN invoice_date = :today_count_date THEN 1 ELSE 0 END), 0) AS today_invoice_count,
                COALESCE(SUM(CASE WHEN invoice_date BETWEEN :month_start AND :month_end THEN total_amount ELSE 0 END), 0.00) AS month_sales
             FROM invoices
             WHERE status = 'finalized'
               AND invoice_date BETWEEN :scope_start AND :scope_end",
            [
                'today' => $today,
                'today_count_date' => $today,
                'month_start' => $monthStart,
                'month_end' => $monthEnd,
                'scope_start' => min($today, $monthStart),
                'scope_end' => max($today, $monthEnd),
            ]
        );

        return [
            'today_sales' => number_format((float) ($row['today_sales'] ?? 0), 2, '.', ''),
            'today_invoice_count' => (int) ($row['today_invoice_count'] ?? 0),
            'month_sales' => number_format((float) ($row['month_sales'] ?? 0), 2, '.', ''),
        ];
    }

    public function getMonthPurchasesTotal(string $monthStart, string $monthEnd): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(total_amount), 0.00) AS month_purchases
             FROM purchases
             WHERE status = 'received'
               AND purchase_date BETWEEN :month_start AND :month_end",
            [
                'month_start' => $monthStart,
                'month_end' => $monthEnd,
            ]
        );

        return number_format((float) ($row['month_purchases'] ?? 0), 2, '.', '');
    }

    public function getCustomerReceivables(): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(GREATEST(i.total_amount - COALESCE(p.paid_total, 0.00) - COALESCE(sr.returned_total, 0.00), 0.00)), 0.00) AS receivables
             FROM invoices i
             LEFT JOIN (
                 SELECT invoice_id, SUM(amount) AS paid_total
                 FROM payments
                 WHERE status = 'completed'
                 GROUP BY invoice_id
             ) p ON p.invoice_id = i.id
             LEFT JOIN (
                 SELECT invoice_id, SUM(total_amount) AS returned_total
                 FROM sales_returns
                 WHERE status = 'completed'
                 GROUP BY invoice_id
             ) sr ON sr.invoice_id = i.id
             WHERE i.status = 'finalized'"
        );

        return number_format((float) ($row['receivables'] ?? 0), 2, '.', '');
    }

    public function getSupplierPayables(): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(GREATEST(pu.total_amount - COALESCE(sp.paid_total, 0.00) - COALESCE(pr.returned_total, 0.00), 0.00)), 0.00) AS payables
             FROM purchases pu
             LEFT JOIN (
                 SELECT purchase_id, SUM(amount) AS paid_total
                 FROM supplier_payments
                 WHERE status = 'completed' AND purchase_id IS NOT NULL
                 GROUP BY purchase_id
             ) sp ON sp.purchase_id = pu.id
             LEFT JOIN (
                 SELECT purchase_id, SUM(total_amount) AS returned_total
                 FROM purchase_returns
                 WHERE status = 'completed'
                 GROUP BY purchase_id
             ) pr ON pr.purchase_id = pu.id
             WHERE pu.status = 'received'"
        );

        return number_format((float) ($row['payables'] ?? 0), 2, '.', '');
    }

    /**
     * @return list<array{period_key: string, total_sales: string, invoice_count: int}>
     */
    public function getDailySalesTrend(string $startDate, string $endDate): array
    {
        $rows = $this->fetchAll(
            "SELECT
                DATE_FORMAT(invoice_date, '%Y-%m-%d') AS period_key,
                COALESCE(SUM(total_amount), 0.00) AS total_sales,
                COUNT(*) AS invoice_count
             FROM invoices
             WHERE status = 'finalized'
               AND invoice_date BETWEEN :start_date AND :end_date
             GROUP BY invoice_date
             ORDER BY invoice_date ASC",
            [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ]
        );

        return array_map(static fn (array $r): array => [
            'period_key' => (string) $r['period_key'],
            'total_sales' => number_format((float) $r['total_sales'], 2, '.', ''),
            'invoice_count' => (int) $r['invoice_count'],
        ], $rows);
    }

    /**
     * @return list<array{period_key: string, total_sales: string, invoice_count: int}>
     */
    public function getMonthlySalesTrend(string $startDate, string $endDate): array
    {
        $rows = $this->fetchAll(
            "SELECT
                DATE_FORMAT(invoice_date, '%Y-%m') AS period_key,
                COALESCE(SUM(total_amount), 0.00) AS total_sales,
                COUNT(*) AS invoice_count
             FROM invoices
             WHERE status = 'finalized'
               AND invoice_date BETWEEN :start_date AND :end_date
             GROUP BY DATE_FORMAT(invoice_date, '%Y-%m')
             ORDER BY period_key ASC",
            [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ]
        );

        return array_map(static fn (array $r): array => [
            'period_key' => (string) $r['period_key'],
            'total_sales' => number_format((float) $r['total_sales'], 2, '.', ''),
            'invoice_count' => (int) $r['invoice_count'],
        ], $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getLowStockProducts(int $limit = 10): array
    {
        return $this->fetchAll(
            "SELECT
                p.id,
                p.name,
                p.sku,
                p.current_stock,
                p.min_stock_level,
                u.short_name AS unit_short_name
             FROM products p
             INNER JOIN units u ON u.id = p.unit_id
             WHERE p.is_active = 1
               AND p.min_stock_level > 0
               AND p.current_stock <= p.min_stock_level
             ORDER BY (p.current_stock <= 0) DESC, (CAST(p.current_stock AS SIGNED) - CAST(p.min_stock_level AS SIGNED)) ASC, p.name ASC
             LIMIT " . max(1, min(50, $limit))
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentSales(int $limit = 5): array
    {
        return $this->fetchAll(
            "SELECT
                i.id,
                i.invoice_number,
                COALESCE(c.name, i.customer_name_snapshot) AS customer_name,
                i.invoice_date,
                i.total_amount,
                i.payment_status
             FROM invoices i
             LEFT JOIN customers c ON c.id = i.customer_id
             WHERE i.status = 'finalized'
             ORDER BY i.invoice_date DESC, i.id DESC
             LIMIT " . max(1, min(20, $limit))
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentPurchases(int $limit = 5): array
    {
        return $this->fetchAll(
            "SELECT
                pu.id,
                pu.purchase_number,
                pu.supplier_invoice_number,
                s.name AS supplier_name,
                pu.purchase_date,
                pu.total_amount,
                pu.payment_status
             FROM purchases pu
             INNER JOIN suppliers s ON s.id = pu.supplier_id
             WHERE pu.status = 'received'
             ORDER BY pu.purchase_date DESC, pu.id DESC
             LIMIT " . max(1, min(20, $limit))
        );
    }
}
