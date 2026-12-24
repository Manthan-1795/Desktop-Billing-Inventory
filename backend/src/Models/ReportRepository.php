<?php

declare(strict_types=1);

namespace App\Models;

final class ReportRepository extends BaseRepository
{
    public function getSalesSummary(string $dateFrom, string $dateTo): array
    {
        $inv = $this->fetchOne(
            "SELECT
                COUNT(*) AS invoice_count,
                COALESCE(SUM(subtotal), 0.00) AS gross_subtotal,
                COALESCE(SUM(discount_amount), 0.00) AS total_discounts,
                COALESCE(SUM(taxable_amount), 0.00) AS taxable_sales,
                COALESCE(SUM(cgst_amount + sgst_amount + igst_amount), 0.00) AS total_gst,
                COALESCE(SUM(total_amount), 0.00) AS gross_sales
             FROM invoices
             WHERE status = 'finalized'
               AND invoice_date >= :date_from AND invoice_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $ret = $this->fetchOne(
            "SELECT
                COUNT(*) AS return_count,
                COALESCE(SUM(subtotal), 0.00) AS return_taxable,
                COALESCE(SUM(cgst_amount + sgst_amount + igst_amount), 0.00) AS return_gst,
                COALESCE(SUM(total_amount), 0.00) AS total_returns
             FROM sales_returns
             WHERE status = 'completed'
               AND return_date >= :date_from AND return_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        return ['invoices' => $inv ?? [], 'returns' => $ret ?? []];
    }

    public function getSalesTrend(string $dateFrom, string $dateTo, string $groupBy): array
    {
        $expr = match ($groupBy) {
            'week' => "DATE_FORMAT(invoice_date, '%x-W%v')",
            'month' => "DATE_FORMAT(invoice_date, '%Y-%m')",
            default => "DATE_FORMAT(invoice_date, '%Y-%m-%d')",
        };

        return $this->fetchAll(
            "SELECT
                {$expr} AS period_key,
                COUNT(*) AS invoice_count,
                COALESCE(SUM(taxable_amount), 0.00) AS taxable_amount,
                COALESCE(SUM(cgst_amount + sgst_amount + igst_amount), 0.00) AS gst_amount,
                COALESCE(SUM(total_amount), 0.00) AS total_amount
             FROM invoices
             WHERE status = 'finalized'
               AND invoice_date >= :date_from AND invoice_date <= :date_to
             GROUP BY {$expr}
             ORDER BY period_key ASC",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );
    }

    public function getSalesByCustomer(string $dateFrom, string $dateTo, string $search, int $page, int $perPage): array
    {
        $where = ["i.status = 'finalized'", 'i.invoice_date >= :date_from', 'i.invoice_date <= :date_to'];
        $params = ['date_from' => $dateFrom, 'date_to' => $dateTo];
        if ($search !== '') {
            $where[] = 'COALESCE(c.name, i.customer_name_snapshot) LIKE :search';
            $params['search'] = '%' . $search . '%';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $offset = ($page - 1) * $perPage;

        $total = (int) (($this->fetchOne(
            "SELECT COUNT(DISTINCT COALESCE(CAST(i.customer_id AS CHAR), i.customer_name_snapshot)) AS total
             FROM invoices i LEFT JOIN customers c ON c.id = i.customer_id {$whereSql}",
            $params
        ))['total'] ?? 0);

        $items = $this->fetchAll(
            "SELECT
                COALESCE(c.name, i.customer_name_snapshot) AS customer_name,
                COUNT(*) AS invoice_count,
                COALESCE(SUM(i.taxable_amount), 0.00) AS taxable_amount,
                COALESCE(SUM(i.cgst_amount + i.sgst_amount + i.igst_amount), 0.00) AS gst_amount,
                COALESCE(SUM(i.total_amount), 0.00) AS total_amount
             FROM invoices i
             LEFT JOIN customers c ON c.id = i.customer_id
             {$whereSql}
             GROUP BY i.customer_id, COALESCE(c.name, i.customer_name_snapshot)
             ORDER BY total_amount DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => max(1, (int) ceil($total / $perPage))]];
    }

    public function getSalesByProduct(string $dateFrom, string $dateTo, string $search, int $page, int $perPage): array
    {
        $where = ["i.status = 'finalized'", 'i.invoice_date >= :date_from', 'i.invoice_date <= :date_to'];
        $params = ['date_from' => $dateFrom, 'date_to' => $dateTo];
        if ($search !== '') {
            $where[] = '(ii.product_name LIKE :s_name OR ii.sku LIKE :s_sku)';
            $params['s_name'] = '%' . $search . '%';
            $params['s_sku'] = '%' . $search . '%';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $offset = ($page - 1) * $perPage;

        $total = (int) (($this->fetchOne(
            "SELECT COUNT(DISTINCT ii.product_id) AS total FROM invoice_items ii INNER JOIN invoices i ON i.id = ii.invoice_id {$whereSql}",
            $params
        ))['total'] ?? 0);

        $items = $this->fetchAll(
            "SELECT
                ii.product_id,
                MAX(ii.product_name) AS product_name,
                MAX(ii.sku) AS sku,
                MAX(ii.unit_short_name) AS unit_short_name,
                COALESCE(SUM(ii.quantity), 0.000) AS quantity_sold,
                COALESCE(SUM(ii.taxable_amount), 0.00) AS taxable_amount,
                COALESCE(SUM(ii.cgst_amount + ii.sgst_amount + ii.igst_amount), 0.00) AS gst_amount,
                COALESCE(SUM(ii.line_total), 0.00) AS total_amount
             FROM invoice_items ii
             INNER JOIN invoices i ON i.id = ii.invoice_id
             {$whereSql}
             GROUP BY ii.product_id
             ORDER BY total_amount DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => max(1, (int) ceil($total / $perPage))]];
    }

    public function getPurchasesSummary(string $dateFrom, string $dateTo): array
    {
        $pur = $this->fetchOne(
            "SELECT
                COUNT(*) AS purchase_count,
                COALESCE(SUM(subtotal), 0.00) AS gross_subtotal,
                COALESCE(SUM(discount_amount), 0.00) AS total_discounts,
                COALESCE(SUM(taxable_amount), 0.00) AS taxable_purchases,
                COALESCE(SUM(cgst_amount + sgst_amount + igst_amount), 0.00) AS total_gst,
                COALESCE(SUM(total_amount), 0.00) AS gross_purchases
             FROM purchases
             WHERE status = 'received'
               AND purchase_date >= :date_from AND purchase_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $ret = $this->fetchOne(
            "SELECT
                COUNT(*) AS return_count,
                COALESCE(SUM(subtotal), 0.00) AS return_taxable,
                COALESCE(SUM(cgst_amount + sgst_amount + igst_amount), 0.00) AS return_gst,
                COALESCE(SUM(total_amount), 0.00) AS total_returns
             FROM purchase_returns
             WHERE status = 'completed'
               AND return_date >= :date_from AND return_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        return ['purchases' => $pur ?? [], 'returns' => $ret ?? []];
    }

    public function getPurchasesTrend(string $dateFrom, string $dateTo, string $groupBy): array
    {
        $expr = match ($groupBy) {
            'week' => "DATE_FORMAT(purchase_date, '%x-W%v')",
            'month' => "DATE_FORMAT(purchase_date, '%Y-%m')",
            default => "DATE_FORMAT(purchase_date, '%Y-%m-%d')",
        };

        return $this->fetchAll(
            "SELECT
                {$expr} AS period_key,
                COUNT(*) AS purchase_count,
                COALESCE(SUM(taxable_amount), 0.00) AS taxable_amount,
                COALESCE(SUM(cgst_amount + sgst_amount + igst_amount), 0.00) AS gst_amount,
                COALESCE(SUM(total_amount), 0.00) AS total_amount
             FROM purchases
             WHERE status = 'received'
               AND purchase_date >= :date_from AND purchase_date <= :date_to
             GROUP BY {$expr}
             ORDER BY period_key ASC",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );
    }

    public function getPurchasesBySupplier(string $dateFrom, string $dateTo, string $search, int $page, int $perPage): array
    {
        $where = ["pu.status = 'received'", 'pu.purchase_date >= :date_from', 'pu.purchase_date <= :date_to'];
        $params = ['date_from' => $dateFrom, 'date_to' => $dateTo];
        if ($search !== '') {
            $where[] = 's.name LIKE :search';
            $params['search'] = '%' . $search . '%';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $offset = ($page - 1) * $perPage;

        $total = (int) (($this->fetchOne(
            "SELECT COUNT(DISTINCT pu.supplier_id) AS total FROM purchases pu INNER JOIN suppliers s ON s.id = pu.supplier_id {$whereSql}",
            $params
        ))['total'] ?? 0);

        $items = $this->fetchAll(
            "SELECT
                pu.supplier_id,
                s.name AS supplier_name,
                COUNT(*) AS purchase_count,
                COALESCE(SUM(pu.taxable_amount), 0.00) AS taxable_amount,
                COALESCE(SUM(pu.cgst_amount + pu.sgst_amount + pu.igst_amount), 0.00) AS gst_amount,
                COALESCE(SUM(pu.total_amount), 0.00) AS total_amount
             FROM purchases pu
             INNER JOIN suppliers s ON s.id = pu.supplier_id
             {$whereSql}
             GROUP BY pu.supplier_id, s.name
             ORDER BY total_amount DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => max(1, (int) ceil($total / $perPage))]];
    }

    public function getPurchasesByProduct(string $dateFrom, string $dateTo, string $search, int $page, int $perPage): array
    {
        $where = ["pu.status = 'received'", 'pu.purchase_date >= :date_from', 'pu.purchase_date <= :date_to'];
        $params = ['date_from' => $dateFrom, 'date_to' => $dateTo];
        if ($search !== '') {
            $where[] = '(pi.product_name LIKE :s_name OR pi.sku LIKE :s_sku)';
            $params['s_name'] = '%' . $search . '%';
            $params['s_sku'] = '%' . $search . '%';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $offset = ($page - 1) * $perPage;

        $total = (int) (($this->fetchOne(
            "SELECT COUNT(DISTINCT pi.product_id) AS total FROM purchase_items pi INNER JOIN purchases pu ON pu.id = pi.purchase_id {$whereSql}",
            $params
        ))['total'] ?? 0);

        $items = $this->fetchAll(
            "SELECT
                pi.product_id,
                MAX(pi.product_name) AS product_name,
                MAX(pi.sku) AS sku,
                MAX(pi.unit_short_name) AS unit_short_name,
                COALESCE(SUM(pi.quantity), 0.000) AS quantity_purchased,
                COALESCE(SUM(pi.taxable_amount), 0.00) AS taxable_amount,
                COALESCE(SUM(pi.cgst_amount + pi.sgst_amount + pi.igst_amount), 0.00) AS gst_amount,
                COALESCE(SUM(pi.line_total), 0.00) AS total_amount
             FROM purchase_items pi
             INNER JOIN purchases pu ON pu.id = pi.purchase_id
             {$whereSql}
             GROUP BY pi.product_id
             ORDER BY total_amount DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => max(1, (int) ceil($total / $perPage))]];
    }

    public function getInventoryReport(array $filters): array
    {
        $where = ['p.is_active = 1'];
        $params = [];
        if (!empty($filters['category_id'])) {
            $where[] = 'p.category_id = :category_id';
            $params['category_id'] = (int) $filters['category_id'];
        }
        if (!empty($filters['search'])) {
            $where[] = '(p.name LIKE :s_name OR p.sku LIKE :s_sku)';
            $params['s_name'] = '%' . $filters['search'] . '%';
            $params['s_sku'] = '%' . $filters['search'] . '%';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $prodSummary = $this->fetchOne(
            "SELECT COUNT(*) AS active_products FROM products p {$whereSql}",
            $params
        );
        $varSummary = $this->fetchOne(
            "SELECT
                COALESCE(SUM(CASE WHEN pv.current_stock <= 0 THEN 1 ELSE 0 END), 0) AS out_of_stock_count,
                COALESCE(SUM(CASE WHEN pv.min_stock_level > 0 AND pv.current_stock > 0 AND pv.current_stock <= pv.min_stock_level THEN 1 ELSE 0 END), 0) AS low_stock_count,
                ROUND(COALESCE(SUM(CASE WHEN pv.current_stock > 0 THEN pv.current_stock * COALESCE(pv.cost_price, p.cost_price) ELSE 0.00 END), 0.00), 2) AS total_cost_valuation,
                ROUND(COALESCE(SUM(CASE WHEN pv.current_stock > 0 THEN pv.current_stock * COALESCE(pv.selling_price, p.selling_price) ELSE 0.00 END), 0.00), 2) AS total_retail_valuation
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             {$whereSql}
             AND pv.is_active = 1",
            $params
        );
        $summary = [
            'active_products' => (int) ($prodSummary['active_products'] ?? 0),
            'out_of_stock_count' => (int) ($varSummary['out_of_stock_count'] ?? 0),
            'low_stock_count' => (int) ($varSummary['low_stock_count'] ?? 0),
            'total_cost_valuation' => $varSummary['total_cost_valuation'] ?? '0.00',
            'total_retail_valuation' => $varSummary['total_retail_valuation'] ?? '0.00',
        ];

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $offset = ($page - 1) * $perPage;
        $total = (int) ($summary['active_products'] ?? 0);

        $items = $this->fetchAll(
            "SELECT
                p.id,
                p.sku,
                p.name,
                c.name AS category_name,
                u.short_name AS unit_short_name,
                p.current_stock,
                p.min_stock_level,
                p.cost_price,
                p.selling_price,
                ROUND(p.current_stock * p.cost_price, 2) AS stock_value
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id
             INNER JOIN units u ON u.id = p.unit_id
             {$whereSql}
             ORDER BY p.name ASC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        $movWhere = [];
        $movParams = [];
        if (!empty($filters['date_from'])) {
            $movWhere[] = 'DATE(sm.created_at) >= :date_from';
            $movParams['date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $movWhere[] = 'DATE(sm.created_at) <= :date_to';
            $movParams['date_to'] = $filters['date_to'];
        }
        $movWhereSql = $movWhere === [] ? '' : 'WHERE ' . implode(' AND ', $movWhere);

        $movementSummary = $this->fetchAll(
            "SELECT
                sm.movement_type,
                COUNT(*) AS entry_count,
                COALESCE(SUM(sm.quantity_change), 0.000) AS net_quantity
             FROM stock_movements sm
             {$movWhereSql}
             GROUP BY sm.movement_type
             ORDER BY sm.movement_type ASC",
            $movParams
        );

        $variantItems = $this->fetchAll(
            "SELECT
                pv.id,
                pv.product_id,
                p.name AS product_name,
                p.sku,
                pv.size,
                pv.colour,
                pv.colour_hex,
                pv.variant_sku,
                u.short_name AS unit_short_name,
                pv.current_stock,
                pv.min_stock_level,
                COALESCE(pv.cost_price, p.cost_price) AS cost_price,
                COALESCE(pv.selling_price, p.selling_price) AS selling_price,
                ROUND(pv.current_stock * COALESCE(pv.cost_price, p.cost_price), 2) AS stock_value
             FROM product_variants pv
             INNER JOIN products p ON p.id = pv.product_id
             INNER JOIN units u ON u.id = p.unit_id
             {$whereSql}
             AND pv.is_active = 1
             ORDER BY p.name ASC, (pv.size = 'Default') DESC, pv.size ASC, pv.colour ASC
             LIMIT 200",
            $params
        );

        return [
            'summary' => $summary ?? [],
            'movement_summary' => $movementSummary,
            'items' => $items,
            'variant_items' => $variantItems,
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => max(1, (int) ceil($total / $perPage))],
        ];
    }

    public function getProfitAndLossData(string $dateFrom, string $dateTo): array
    {
        $sales = $this->fetchOne(
            "SELECT
                COALESCE(SUM(taxable_amount), 0.00) AS sales_ex_gst,
                COALESCE(SUM(total_amount), 0.00) AS sales_inc_gst
             FROM invoices
             WHERE status = 'finalized'
               AND invoice_date >= :date_from AND invoice_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $returns = $this->fetchOne(
            "SELECT
                COALESCE(SUM(subtotal), 0.00) AS returns_ex_gst,
                COALESCE(SUM(total_amount), 0.00) AS returns_inc_gst
             FROM sales_returns
             WHERE status = 'completed'
               AND return_date >= :date_from AND return_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        // Estimated COGS using current product cost_price (schema does not snapshot cost_price on invoice_items)
        $soldCost = $this->fetchOne(
            "SELECT COALESCE(SUM(ii.quantity * p.cost_price), 0.00) AS est_cogs
             FROM invoice_items ii
             INNER JOIN invoices i ON i.id = ii.invoice_id
             INNER JOIN products p ON p.id = ii.product_id
             WHERE i.status = 'finalized'
               AND i.invoice_date >= :date_from AND i.invoice_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $returnedCost = $this->fetchOne(
            "SELECT COALESCE(SUM(sri.quantity * p.cost_price), 0.00) AS est_ret_cogs
             FROM sales_return_items sri
             INNER JOIN sales_returns sr ON sr.id = sri.sales_return_id
             INNER JOIN products p ON p.id = sri.product_id
             WHERE sr.status = 'completed'
               AND sr.return_date >= :date_from AND sr.return_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $expenses = $this->fetchOne(
            "SELECT
                COALESCE(SUM(amount), 0.00) AS expenses_ex_gst,
                COALESCE(SUM(total_amount), 0.00) AS expenses_total
             FROM expenses
             WHERE status = 'recorded'
               AND expense_date >= :date_from AND expense_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        return [
            'sales' => $sales ?? [],
            'returns' => $returns ?? [],
            'sold_cost' => $soldCost['est_cogs'] ?? '0.00',
            'returned_cost' => $returnedCost['est_ret_cogs'] ?? '0.00',
            'expenses' => $expenses ?? [],
        ];
    }

    public function getGstSummary(string $dateFrom, string $dateTo): array
    {
        $salesByTaxType = $this->fetchAll(
            "SELECT
                ii.tax_type,
                COALESCE(SUM(CASE WHEN ii.tax_type = 'non_gst' THEN 0 ELSE ii.taxable_amount END), 0.00) AS taxable_amount,
                COALESCE(SUM(ii.cgst_amount), 0.00) AS cgst_amount,
                COALESCE(SUM(ii.sgst_amount), 0.00) AS sgst_amount,
                COALESCE(SUM(ii.igst_amount), 0.00) AS igst_amount,
                COALESCE(SUM(ii.line_total), 0.00) AS total_amount
             FROM invoice_items ii
             INNER JOIN invoices i ON i.id = ii.invoice_id
             WHERE i.status = 'finalized'
               AND i.invoice_date >= :date_from AND i.invoice_date <= :date_to
             GROUP BY ii.tax_type
             ORDER BY ii.tax_type ASC",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $salesTotals = $this->fetchOne(
            "SELECT
                COALESCE(SUM(CASE WHEN cgst_amount + sgst_amount + igst_amount > 0 THEN taxable_amount ELSE 0 END), 0.00) AS taxable_amount,
                COALESCE(SUM(cgst_amount), 0.00) AS cgst_amount,
                COALESCE(SUM(sgst_amount), 0.00) AS sgst_amount,
                COALESCE(SUM(igst_amount), 0.00) AS igst_amount,
                COALESCE(SUM(total_amount), 0.00) AS total_amount
             FROM invoices
             WHERE status = 'finalized'
               AND invoice_date >= :date_from AND invoice_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $salesReturns = $this->fetchOne(
            "SELECT
                COALESCE(SUM(CASE WHEN cgst_amount + sgst_amount + igst_amount > 0 THEN subtotal ELSE 0 END), 0.00) AS taxable_amount,
                COALESCE(SUM(cgst_amount), 0.00) AS cgst_amount,
                COALESCE(SUM(sgst_amount), 0.00) AS sgst_amount,
                COALESCE(SUM(igst_amount), 0.00) AS igst_amount,
                COALESCE(SUM(total_amount), 0.00) AS total_amount
             FROM sales_returns
             WHERE status = 'completed'
               AND return_date >= :date_from AND return_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $purchaseTotals = $this->fetchOne(
            "SELECT
                COALESCE(SUM(taxable_amount), 0.00) AS taxable_amount,
                COALESCE(SUM(cgst_amount), 0.00) AS cgst_amount,
                COALESCE(SUM(sgst_amount), 0.00) AS sgst_amount,
                COALESCE(SUM(igst_amount), 0.00) AS igst_amount,
                COALESCE(SUM(total_amount), 0.00) AS total_amount
             FROM purchases
             WHERE status = 'received'
               AND purchase_date >= :date_from AND purchase_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        $purchaseReturns = $this->fetchOne(
            "SELECT
                COALESCE(SUM(subtotal), 0.00) AS taxable_amount,
                COALESCE(SUM(cgst_amount), 0.00) AS cgst_amount,
                COALESCE(SUM(sgst_amount), 0.00) AS sgst_amount,
                COALESCE(SUM(igst_amount), 0.00) AS igst_amount,
                COALESCE(SUM(total_amount), 0.00) AS total_amount
             FROM purchase_returns
             WHERE status = 'completed'
               AND return_date >= :date_from AND return_date <= :date_to",
            ['date_from' => $dateFrom, 'date_to' => $dateTo]
        );

        return [
            'sales_by_tax_type' => $salesByTaxType,
            'sales_totals' => $salesTotals ?? [],
            'sales_returns' => $salesReturns ?? [],
            'purchase_totals' => $purchaseTotals ?? [],
            'purchase_returns' => $purchaseReturns ?? [],
        ];
    }

    public function getCustomerOutstanding(string $search, int $page, int $perPage): array
    {
        $where = ["i.status = 'finalized'"];
        $params = [];
        if ($search !== '') {
            $where[] = '(COALESCE(c.name, i.customer_name_snapshot) LIKE :s_name OR i.invoice_number LIKE :s_num)';
            $params['s_name'] = '%' . $search . '%';
            $params['s_num'] = '%' . $search . '%';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $offset = ($page - 1) * $perPage;

        $baseQuery = "FROM invoices i
             LEFT JOIN customers c ON c.id = i.customer_id
             LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid_total FROM payments WHERE status = 'completed' GROUP BY invoice_id) p ON p.invoice_id = i.id
             LEFT JOIN (SELECT invoice_id, SUM(total_amount) AS returned_total FROM sales_returns WHERE status = 'completed' GROUP BY invoice_id) sr ON sr.invoice_id = i.id
             {$whereSql}
             AND GREATEST(i.total_amount - COALESCE(p.paid_total, 0.00) - COALESCE(sr.returned_total, 0.00), 0.00) > 0";

        $summary = $this->fetchOne(
            "SELECT
                COUNT(*) AS open_invoices,
                COALESCE(SUM(GREATEST(i.total_amount - COALESCE(p.paid_total, 0.00) - COALESCE(sr.returned_total, 0.00), 0.00)), 0.00) AS total_receivables
             {$baseQuery}",
            $params
        );
        $total = (int) ($summary['open_invoices'] ?? 0);

        $items = $this->fetchAll(
            "SELECT
                i.id,
                i.invoice_number,
                i.invoice_date,
                COALESCE(c.name, i.customer_name_snapshot) AS customer_name,
                i.total_amount,
                COALESCE(p.paid_total, 0.00) AS paid_amount,
                COALESCE(sr.returned_total, 0.00) AS returned_amount,
                GREATEST(i.total_amount - COALESCE(p.paid_total, 0.00) - COALESCE(sr.returned_total, 0.00), 0.00) AS outstanding_amount
             {$baseQuery}
             ORDER BY outstanding_amount DESC, i.invoice_date ASC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return [
            'summary' => $summary ?? [],
            'items' => $items,
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => max(1, (int) ceil($total / $perPage))],
        ];
    }

    public function getSupplierOutstanding(string $search, int $page, int $perPage): array
    {
        $where = ["pu.status = 'received'"];
        $params = [];
        if ($search !== '') {
            $where[] = '(s.name LIKE :s_name OR pu.purchase_number LIKE :s_num)';
            $params['s_name'] = '%' . $search . '%';
            $params['s_num'] = '%' . $search . '%';
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);
        $offset = ($page - 1) * $perPage;

        $baseQuery = "FROM purchases pu
             INNER JOIN suppliers s ON s.id = pu.supplier_id
             LEFT JOIN (SELECT purchase_id, SUM(amount) AS paid_total FROM supplier_payments WHERE status = 'completed' AND purchase_id IS NOT NULL GROUP BY purchase_id) sp ON sp.purchase_id = pu.id
             LEFT JOIN (SELECT purchase_id, SUM(total_amount) AS returned_total FROM purchase_returns WHERE status = 'completed' GROUP BY purchase_id) pr ON pr.purchase_id = pu.id
             {$whereSql}
             AND GREATEST(pu.total_amount - COALESCE(sp.paid_total, 0.00) - COALESCE(pr.returned_total, 0.00), 0.00) > 0";

        $summary = $this->fetchOne(
            "SELECT
                COUNT(*) AS open_purchases,
                COALESCE(SUM(GREATEST(pu.total_amount - COALESCE(sp.paid_total, 0.00) - COALESCE(pr.returned_total, 0.00), 0.00)), 0.00) AS total_payables
             {$baseQuery}",
            $params
        );
        $total = (int) ($summary['open_purchases'] ?? 0);

        $items = $this->fetchAll(
            "SELECT
                pu.id,
                pu.purchase_number,
                pu.purchase_date,
                s.name AS supplier_name,
                pu.total_amount,
                COALESCE(sp.paid_total, 0.00) AS paid_amount,
                COALESCE(pr.returned_total, 0.00) AS returned_amount,
                GREATEST(pu.total_amount - COALESCE(sp.paid_total, 0.00) - COALESCE(pr.returned_total, 0.00), 0.00) AS outstanding_amount
             {$baseQuery}
             ORDER BY outstanding_amount DESC, pu.purchase_date ASC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return [
            'summary' => $summary ?? [],
            'items' => $items,
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => max(1, (int) ceil($total / $perPage))],
        ];
    }

    public function getExpensesReport(string $dateFrom, string $dateTo, string $groupBy, ?int $categoryId): array
    {
        $where = ["e.status = 'recorded'", 'e.expense_date >= :date_from', 'e.expense_date <= :date_to'];
        $params = ['date_from' => $dateFrom, 'date_to' => $dateTo];
        if ($categoryId !== null) {
            $where[] = 'e.expense_category_id = :cat_id';
            $params['cat_id'] = $categoryId;
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $summary = $this->fetchOne(
            "SELECT
                COUNT(*) AS expense_count,
                COALESCE(SUM(e.amount), 0.00) AS net_amount,
                COALESCE(SUM(e.gst_amount), 0.00) AS gst_amount,
                COALESCE(SUM(e.total_amount), 0.00) AS total_amount
             FROM expenses e {$whereSql}",
            $params
        );

        $byCategory = $this->fetchAll(
            "SELECT ec.name AS category_name, COUNT(*) AS expense_count, COALESCE(SUM(e.total_amount), 0.00) AS total_amount
             FROM expenses e INNER JOIN expense_categories ec ON ec.id = e.expense_category_id
             {$whereSql}
             GROUP BY e.expense_category_id, ec.name
             ORDER BY total_amount DESC",
            $params
        );

        $byMethod = $this->fetchAll(
            "SELECT e.payment_method, COUNT(*) AS expense_count, COALESCE(SUM(e.total_amount), 0.00) AS total_amount
             FROM expenses e {$whereSql}
             GROUP BY e.payment_method
             ORDER BY total_amount DESC",
            $params
        );

        $expr = $groupBy === 'month' ? "DATE_FORMAT(e.expense_date, '%Y-%m')" : "DATE_FORMAT(e.expense_date, '%Y-%m-%d')";
        $trend = $this->fetchAll(
            "SELECT {$expr} AS period_key, COUNT(*) AS expense_count, COALESCE(SUM(e.total_amount), 0.00) AS total_amount
             FROM expenses e {$whereSql}
             GROUP BY {$expr}
             ORDER BY period_key ASC",
            $params
        );

        return [
            'summary' => $summary ?? [],
            'by_category' => $byCategory,
            'by_method' => $byMethod,
            'trend' => $trend,
        ];
    }
}
