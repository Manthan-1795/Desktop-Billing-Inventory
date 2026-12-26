<?php

declare(strict_types=1);

namespace App\Models;

final class ReturnRepository extends BaseRepository
{
    public function sources(array $q): array
    {
        // Only fixed identifiers are interpolated. User input is always bound.
        $sales = $q['kind'] === 'sales';
        [$doc, $line, $type, $status, $party, $join, $price] = $sales
            ? ['invoices', 'invoice', 'sales', 'finalized', "COALESCE(c.name, d.customer_name_snapshot, 'Walk-in Customer')",
               'LEFT JOIN customers c ON c.id = d.customer_id', 'unit_price']
            : ['purchases', 'purchase', 'purchase', 'received', 's.name',
               'JOIN suppliers s ON s.id = d.supplier_id', 'unit_cost'];
        $number = "d.{$line}_number";
        $date = "d.{$line}_date";
        $header = "d.id AS document_id, $number AS document_number, $date AS document_date,
                   $party AS party, d.total_amount";
        $params = ['status' => $status];
        $id = (int) ($q['document_id'] ?? 0);
        $barcode = trim($q['barcode'] ?? '');
        if (!$id && $barcode === '') {
            $filter = '';
            if (trim($q['search'] ?? '') !== '') {
                $term = '%' . trim($q['search']) . '%';
                $extra = $sales ? '' : ' OR d.supplier_invoice_number LIKE :ref';
                $filter = " AND ($number LIKE :num OR $party LIKE :party OR DATE_FORMAT($date, '%d/%m/%Y') LIKE :dt$extra)";
                $params += ['num' => $term, 'party' => $term, 'dt' => $term];
                if (!$sales) {
                    $params['ref'] = $term;
                }
            }
            return $this->fetchAll("SELECT $header FROM $doc d $join WHERE d.status = :status $filter
                ORDER BY $date DESC, d.id DESC LIMIT 50", $params);
        }
        $filter = $id ? 'd.id = :lookup' : 'pv.barcode = :lookup';
        $params['lookup'] = $id ?: $barcode;
        return $this->fetchAll(
            "SELECT $header, i.id AS item_id, i.product_id, i.variant_id, pv.barcode, pv.current_stock,
                    i.product_name, i.size_snapshot, i.colour_snapshot, i.unit_short_name, i.quantity,
                    i.$price AS unit_price, i.discount_percent, i.gst_rate, i.line_total,
                    i.cgst_amount, i.sgst_amount, i.igst_amount,
                    COALESCE((SELECT SUM(ri.quantity) FROM {$type}_return_items ri
                        JOIN {$type}_returns r ON r.id = ri.{$type}_return_id
                        WHERE ri.{$line}_item_id = i.id AND r.status = 'completed'), 0) AS returned_quantity
             FROM $doc d $join JOIN {$line}_items i ON i.{$line}_id = d.id
             LEFT JOIN product_variants pv ON pv.id = i.variant_id AND pv.product_id = i.product_id
             WHERE d.status = :status AND $filter ORDER BY $date DESC, d.id DESC, i.id", $params
        );
    }

    public function paginateSalesReturns(array $filters): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['search'])) {
            $where[] = '(sr.return_number LIKE :s_rnum OR i.invoice_number LIKE :s_inum OR COALESCE(c.name, i.customer_name_snapshot) LIKE :s_cname)';
            $term = '%' . $filters['search'] . '%';
            $params['s_rnum'] = $term;
            $params['s_inum'] = $term;
            $params['s_cname'] = $term;
        }
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $total = (int) (($this->fetchOne(
            "SELECT COUNT(*) AS total FROM sales_returns sr INNER JOIN invoices i ON i.id = sr.invoice_id LEFT JOIN customers c ON c.id = sr.customer_id {$whereSql}",
            $params
        ))['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $items = $this->fetchAll(
            "SELECT sr.*, i.invoice_number, COALESCE(c.name, i.customer_name_snapshot) AS customer_name
             FROM sales_returns sr
             INNER JOIN invoices i ON i.id = sr.invoice_id
             LEFT JOIN customers c ON c.id = sr.customer_id
             {$whereSql}
             ORDER BY sr.return_date DESC, sr.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages]];
    }

    public function paginatePurchaseReturns(array $filters): array
    {
        $where = [];
        $params = [];
        if (!empty($filters['search'])) {
            $where[] = '(pr.return_number LIKE :s_rnum OR pu.purchase_number LIKE :s_pnum OR s.name LIKE :s_sname)';
            $term = '%' . $filters['search'] . '%';
            $params['s_rnum'] = $term;
            $params['s_pnum'] = $term;
            $params['s_sname'] = $term;
        }
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $total = (int) (($this->fetchOne(
            "SELECT COUNT(*) AS total FROM purchase_returns pr INNER JOIN purchases pu ON pu.id = pr.purchase_id INNER JOIN suppliers s ON s.id = pr.supplier_id {$whereSql}",
            $params
        ))['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $items = $this->fetchAll(
            "SELECT pr.*, pu.purchase_number, s.name AS supplier_name
             FROM purchase_returns pr
             INNER JOIN purchases pu ON pu.id = pr.purchase_id
             INNER JOIN suppliers s ON s.id = pr.supplier_id
             {$whereSql}
             ORDER BY pr.return_date DESC, pr.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages]];
    }

    public function findSalesReturnById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT sr.*, i.invoice_number, COALESCE(c.name, i.customer_name_snapshot) AS customer_name
             FROM sales_returns sr
             INNER JOIN invoices i ON i.id = sr.invoice_id
             LEFT JOIN customers c ON c.id = sr.customer_id
             WHERE sr.id = :id",
            ['id' => $id]
        );
    }

    public function getSalesReturnItems(int $returnId): array
    {
        return $this->fetchAll(
            'SELECT sri.*, ii.product_name, ii.sku, ii.size_snapshot, ii.colour_snapshot, ii.unit_short_name
             FROM sales_return_items sri
             INNER JOIN invoice_items ii ON ii.id = sri.invoice_item_id
             WHERE sri.sales_return_id = :id ORDER BY sri.id ASC',
            ['id' => $returnId]
        );
    }

    public function findPurchaseReturnById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT pr.*, pu.purchase_number, s.name AS supplier_name
             FROM purchase_returns pr
             INNER JOIN purchases pu ON pu.id = pr.purchase_id
             INNER JOIN suppliers s ON s.id = pr.supplier_id
             WHERE pr.id = :id",
            ['id' => $id]
        );
    }

    public function getPurchaseReturnItems(int $returnId): array
    {
        return $this->fetchAll(
            'SELECT pri.*, pi.product_name, pi.sku, pi.size_snapshot, pi.colour_snapshot, pi.unit_short_name
             FROM purchase_return_items pri
             INNER JOIN purchase_items pi ON pi.id = pri.purchase_item_id
             WHERE pri.purchase_return_id = :id ORDER BY pri.id ASC',
            ['id' => $returnId]
        );
    }

    public function getAlreadyReturnedInvoiceItemQty(int $invoiceItemId): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(sri.quantity), 0) AS qty
             FROM sales_return_items sri
             INNER JOIN sales_returns sr ON sr.id = sri.sales_return_id
             WHERE sri.invoice_item_id = :id AND sr.status = 'completed'",
            ['id' => $invoiceItemId]
        );
        return (string) (int) round((float) ($row['qty'] ?? 0));
    }

    public function getAlreadyReturnedPurchaseItemQty(int $purchaseItemId): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(pri.quantity), 0) AS qty
             FROM purchase_return_items pri
             INNER JOIN purchase_returns pr ON pr.id = pri.purchase_return_id
             WHERE pri.purchase_item_id = :id AND pr.status = 'completed'",
            ['id' => $purchaseItemId]
        );
        return (string) (int) round((float) ($row['qty'] ?? 0));
    }

    public function nextReturnNumber(string $type): string
    {
        $settings = $this->fetchOne('SELECT id, sales_return_prefix, next_sales_return_number, purchase_return_prefix, next_purchase_return_number, number_padding FROM invoice_settings LIMIT 1 FOR UPDATE');
        if ($settings === null) {
            return ($type === 'sales' ? 'SRN-' : 'PRN-') . gmdate('YmdHis');
        }

        $padding = max(1, (int) $settings['number_padding']);
        if ($type === 'sales') {
            $num = (int) $settings['next_sales_return_number'];
            $prefix = (string) $settings['sales_return_prefix'];
            $this->execute('UPDATE invoice_settings SET next_sales_return_number = :n WHERE id = :id', ['n' => $num + 1, 'id' => (int) $settings['id']]);
        } else {
            $num = (int) $settings['next_purchase_return_number'];
            $prefix = (string) $settings['purchase_return_prefix'];
            $this->execute('UPDATE invoice_settings SET next_purchase_return_number = :n WHERE id = :id', ['n' => $num + 1, 'id' => (int) $settings['id']]);
        }

        return $prefix . str_pad((string) $num, $padding, '0', STR_PAD_LEFT);
    }

    public function insertSalesReturnHeader(array $data): int
    {
        $this->execute(
            'INSERT INTO sales_returns (invoice_id, customer_id, return_number, return_date, subtotal, cgst_amount, sgst_amount, igst_amount, round_off, total_amount, refund_amount, refund_method, reason, status)
             VALUES (:invoice_id, :customer_id, :return_number, :return_date, :subtotal, :cgst_amount, :sgst_amount, :igst_amount, :round_off, :total_amount, :refund_amount, :refund_method, :reason, :status)',
            [
                'invoice_id' => $data['invoice_id'],
                'customer_id' => $data['customer_id'],
                'return_number' => $data['return_number'],
                'return_date' => $data['return_date'],
                'subtotal' => $data['subtotal'],
                'cgst_amount' => $data['cgst_amount'],
                'sgst_amount' => $data['sgst_amount'],
                'igst_amount' => $data['igst_amount'],
                'round_off' => $data['round_off'],
                'total_amount' => $data['total_amount'],
                'refund_amount' => $data['refund_amount'],
                'refund_method' => $data['refund_method'],
                'reason' => $data['reason'],
                'status' => 'completed',
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function insertSalesReturnItem(int $returnId, array $item): void
    {
        $this->execute(
            'INSERT INTO sales_return_items (sales_return_id, invoice_item_id, product_id, variant_id, quantity, unit_price, taxable_amount, gst_rate, cgst_amount, sgst_amount, igst_amount, line_total)
             VALUES (:sales_return_id, :invoice_item_id, :product_id, :variant_id, :quantity, :unit_price, :taxable_amount, :gst_rate, :cgst_amount, :sgst_amount, :igst_amount, :line_total)',
            [
                'sales_return_id' => $returnId,
                'invoice_item_id' => $item['invoice_item_id'],
                'product_id' => $item['product_id'],
                'variant_id' => $item['variant_id'] ?? null,
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'taxable_amount' => $item['taxable_amount'],
                'gst_rate' => $item['gst_rate'],
                'cgst_amount' => $item['cgst_amount'],
                'sgst_amount' => $item['sgst_amount'],
                'igst_amount' => $item['igst_amount'],
                'line_total' => $item['line_total'],
            ]
        );
    }

    public function insertPurchaseReturnHeader(array $data): int
    {
        $this->execute(
            'INSERT INTO purchase_returns (purchase_id, supplier_id, return_number, return_date, subtotal, cgst_amount, sgst_amount, igst_amount, round_off, total_amount, reason, status)
             VALUES (:purchase_id, :supplier_id, :return_number, :return_date, :subtotal, :cgst_amount, :sgst_amount, :igst_amount, :round_off, :total_amount, :reason, :status)',
            [
                'purchase_id' => $data['purchase_id'],
                'supplier_id' => $data['supplier_id'],
                'return_number' => $data['return_number'],
                'return_date' => $data['return_date'],
                'subtotal' => $data['subtotal'],
                'cgst_amount' => $data['cgst_amount'],
                'sgst_amount' => $data['sgst_amount'],
                'igst_amount' => $data['igst_amount'],
                'round_off' => $data['round_off'],
                'total_amount' => $data['total_amount'],
                'reason' => $data['reason'],
                'status' => 'completed',
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function insertPurchaseReturnItem(int $returnId, array $item): void
    {
        $this->execute(
            'INSERT INTO purchase_return_items (purchase_return_id, purchase_item_id, product_id, variant_id, quantity, unit_cost, taxable_amount, gst_rate, cgst_amount, sgst_amount, igst_amount, line_total)
             VALUES (:purchase_return_id, :purchase_item_id, :product_id, :variant_id, :quantity, :unit_cost, :taxable_amount, :gst_rate, :cgst_amount, :sgst_amount, :igst_amount, :line_total)',
            [
                'purchase_return_id' => $returnId,
                'purchase_item_id' => $item['purchase_item_id'],
                'product_id' => $item['product_id'],
                'variant_id' => $item['variant_id'] ?? null,
                'quantity' => $item['quantity'],
                'unit_cost' => $item['unit_price'],
                'taxable_amount' => $item['taxable_amount'],
                'gst_rate' => $item['gst_rate'],
                'cgst_amount' => $item['cgst_amount'],
                'sgst_amount' => $item['sgst_amount'],
                'igst_amount' => $item['igst_amount'],
                'line_total' => $item['line_total'],
            ]
        );
    }
}
