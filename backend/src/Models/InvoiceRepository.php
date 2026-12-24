<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\SalePricing;

final class InvoiceRepository extends BaseRepository
{
    private const SORT_MAP = [
        'invoice_date' => 'i.invoice_date',
        'invoice_number' => 'i.invoice_number',
        'total_amount' => 'i.total_amount',
        'created_at' => 'i.created_at',
    ];

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}}
     */
    public function paginate(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(i.invoice_number LIKE :s_num OR i.customer_name_snapshot LIKE :s_cust OR c.name LIKE :s_cname)';
            $term = '%' . $filters['search'] . '%';
            $params['s_num'] = $term;
            $params['s_cust'] = $term;
            $params['s_cname'] = $term;
        }

        if (!empty($filters['customer_id'])) {
            $where[] = 'i.customer_id = :customer_id';
            $params['customer_id'] = (int) $filters['customer_id'];
        }

        if (!empty($filters['status'])) {
            $where[] = 'i.status = :status';
            $params['status'] = $filters['status'];
        }

        if (!empty($filters['payment_status'])) {
            $where[] = 'i.payment_status = :payment_status';
            $params['payment_status'] = $filters['payment_status'];
        }

        if (!empty($filters['return_status'])) {
            $soldExpr = '(SELECT COALESCE(SUM(ii_rs.quantity), 0) FROM invoice_items ii_rs WHERE ii_rs.invoice_id = i.id)';
            $retExpr = '(SELECT COALESCE(SUM(sri_rs.quantity), 0) FROM sales_return_items sri_rs INNER JOIN sales_returns sr_rs ON sr_rs.id = sri_rs.sales_return_id WHERE sr_rs.invoice_id = i.id)';
            if ($filters['return_status'] === 'none') {
                $where[] = "{$retExpr} <= 0";
            } elseif ($filters['return_status'] === 'partial') {
                $where[] = "{$retExpr} > 0 AND {$retExpr} < {$soldExpr}";
            } elseif ($filters['return_status'] === 'full') {
                $where[] = "{$soldExpr} > 0 AND {$retExpr} >= {$soldExpr}";
            } elseif ($filters['return_status'] === 'returned') {
                $where[] = "{$retExpr} > 0";
            }
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'i.invoice_date >= :date_from';
            $params['date_from'] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $where[] = 'i.invoice_date <= :date_to';
            $params['date_to'] = $filters['date_to'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $countRow = $this->fetchOne(
            "SELECT COUNT(*) AS total
             FROM invoices i
             LEFT JOIN customers c ON c.id = i.customer_id
             {$whereSql}",
            $params
        );
        $total = (int) ($countRow['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $sortCol = self::SORT_MAP[$filters['sort_by'] ?? 'invoice_date'] ?? 'i.invoice_date';
        $sortDir = strtoupper((string) ($filters['sort_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

        $items = $this->fetchAll(
            "SELECT
                i.id,
                i.customer_id,
                COALESCE(c.name, i.customer_name_snapshot) AS customer_name,
                i.customer_name_snapshot,
                i.customer_gstin_snapshot,
                i.invoice_number,
                i.invoice_date,
                i.due_date,
                i.supply_type,
                i.subtotal,
                i.discount_amount,
                i.taxable_amount,
                (i.cgst_amount + i.sgst_amount + i.igst_amount) AS gst_amount,
                i.cgst_amount,
                i.sgst_amount,
                i.igst_amount,
                i.round_off,
                i.total_amount,
                i.paid_amount,
                i.balance_amount,
                i.payment_status,
                i.status,
                i.created_at,
                COALESCE((SELECT SUM(sr.total_amount) FROM sales_returns sr WHERE sr.invoice_id = i.id), 0) AS returned_amount,
                COALESCE((SELECT SUM(ii_q.quantity) FROM invoice_items ii_q WHERE ii_q.invoice_id = i.id), 0) AS sold_quantity,
                COALESCE((SELECT SUM(sri_q.quantity) FROM sales_return_items sri_q INNER JOIN sales_returns sr_q ON sr_q.id = sri_q.sales_return_id WHERE sr_q.invoice_id = i.id), 0) AS returned_quantity
             FROM invoices i
             LEFT JOIN customers c ON c.id = i.customer_id
             {$whereSql}
             ORDER BY {$sortCol} {$sortDir}, i.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        foreach ($items as &$row) {
            $soldQty = (float) ($row['sold_quantity'] ?? 0);
            $retQty = (float) ($row['returned_quantity'] ?? 0);
            $retAmt = (float) ($row['returned_amount'] ?? 0);
            $totAmt = (float) ($row['total_amount'] ?? 0);
            if ($retQty <= 0.0001 && $retAmt <= 0.001) {
                $row['return_status'] = 'none';
            } elseif ($soldQty > 0 && $retQty >= ($soldQty - 0.0001)) {
                $row['return_status'] = 'full';
            } else {
                $row['return_status'] = 'partial';
            }
            $row['returned_amount'] = number_format($retAmt, 2, '.', '');
            $row['net_total_amount'] = number_format(max(0, $totAmt - $retAmt), 2, '.', '');
        }
        unset($row);

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT
                i.*,
                c.phone AS customer_phone,
                c.email AS customer_email,
                c.billing_address AS customer_billing_address,
                c.shipping_address AS customer_shipping_address
             FROM invoices i
             LEFT JOIN customers c ON c.id = i.customer_id
             WHERE i.id = :id",
            ['id' => $id]
        );
    }

    public function findWithItems(int $id): ?array
    {
        $invoice = $this->findById($id);
        if ($invoice === null) {
            return null;
        }
        $invoice['items'] = $this->getItems($id);
        return $invoice['status'] === 'draft' ? SalePricing::draft($invoice, $invoice['items']) : $invoice;
    }

    public function findByIdForUpdate(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM invoices WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getItems(int $invoiceId): array
    {
        return $this->fetchAll(
            'SELECT
                ii.*,
                COALESCE((
                    SELECT SUM(sri.quantity)
                    FROM sales_return_items sri
                    INNER JOIN sales_returns sr ON sr.id = sri.sales_return_id
                    WHERE sri.invoice_item_id = ii.id
                ), 0) AS returned_quantity
             FROM invoice_items ii
             WHERE ii.invoice_id = :invoice_id
             ORDER BY ii.id ASC',
            ['invoice_id' => $invoiceId]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getMovements(int $invoiceId): array
    {
        return $this->fetchAll(
            "SELECT sm.*, p.name AS product_name, p.sku AS product_sku
             FROM stock_movements sm
             INNER JOIN products p ON p.id = sm.product_id
             WHERE sm.reference_type = 'invoice' AND sm.reference_id = :invoice_id
             ORDER BY sm.id ASC",
            ['invoice_id' => $invoiceId]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getPayments(int $invoiceId): array
    {
        return $this->fetchAll(
            'SELECT * FROM payments WHERE invoice_id = :invoice_id ORDER BY payment_date DESC, id DESC',
            ['invoice_id' => $invoiceId]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getSalesReturns(int $invoiceId): array
    {
        $returns = $this->fetchAll(
            'SELECT * FROM sales_returns WHERE invoice_id = :invoice_id ORDER BY return_date DESC, id DESC',
            ['invoice_id' => $invoiceId]
        );
        if ($returns === []) {
            return [];
        }

        $returnIds = array_map(static fn (array $r): int => (int) $r['id'], $returns);
        $placeholders = implode(',', array_fill(0, count($returnIds), '?'));
        $items = $this->fetchAll(
            "SELECT
                sri.*,
                ii.product_name,
                ii.sku,
                ii.size_snapshot,
                ii.colour_snapshot,
                ii.unit_short_name
             FROM sales_return_items sri
             INNER JOIN invoice_items ii ON ii.id = sri.invoice_item_id
             WHERE sri.sales_return_id IN ({$placeholders})
             ORDER BY sri.id ASC",
            $returnIds
        );

        $byReturn = [];
        foreach ($items as $it) {
            $byReturn[(int) $it['sales_return_id']][] = $it;
        }
        foreach ($returns as &$ret) {
            $ret['items'] = $byReturn[(int) $ret['id']] ?? [];
        }
        unset($ret);

        return $returns;
    }

    public function countCompletedPaymentsOrReturns(int $invoiceId): int
    {
        $payRow = $this->fetchOne(
            "SELECT COUNT(*) AS cnt FROM payments WHERE invoice_id = :id AND status = 'completed'",
            ['id' => $invoiceId]
        );
        $retRow = $this->fetchOne(
            "SELECT COUNT(*) AS cnt FROM sales_returns WHERE invoice_id = :id AND status = 'completed'",
            ['id' => $invoiceId]
        );
        return (int) ($payRow['cnt'] ?? 0) + (int) ($retRow['cnt'] ?? 0);
    }

    public function getCompanySettings(): array
    {
        return $this->fetchOne('SELECT * FROM company_settings LIMIT 1') ?? [];
    }

    public function getInvoiceSettings(): array
    {
        return $this->fetchOne('SELECT * FROM invoice_settings LIMIT 1') ?? [];
    }

    public function nextInvoiceNumber(): string
    {
        $settings = $this->fetchOne('SELECT id, invoice_prefix, next_invoice_number, number_padding FROM invoice_settings LIMIT 1 FOR UPDATE');
        if ($settings === null) {
            return 'INV-' . gmdate('YmdHis');
        }

        $num = (int) $settings['next_invoice_number'];
        $padding = max(1, (int) $settings['number_padding']);
        $prefix = (string) $settings['invoice_prefix'];

        $this->execute(
            'UPDATE invoice_settings SET next_invoice_number = :next WHERE id = :id',
            ['next' => $num + 1, 'id' => (int) $settings['id']]
        );

        return $prefix . str_pad((string) $num, $padding, '0', STR_PAD_LEFT);
    }

    public function generateDraftNumber(): string
    {
        return 'DRF-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2)));
    }

    public function insertHeader(array $data): int
    {
        $this->execute(
            'INSERT INTO invoices (
                customer_id, invoice_number, invoice_date, due_date,
                customer_name_snapshot, customer_gstin_snapshot, customer_state_code_snapshot,
                subtotal, discount_type, discount_value, discount_amount, taxable_amount,
                cgst_amount, sgst_amount, igst_amount, round_off, total_amount,
                paid_amount, balance_amount, payment_status, status, notes, business_profile_snapshot
             ) VALUES (
                :customer_id, :invoice_number, :invoice_date, :due_date,
                :customer_name_snapshot, :customer_gstin_snapshot, :customer_state_code_snapshot,
                :subtotal, :discount_type, :discount_value, :discount_amount, :taxable_amount,
                :cgst_amount, :sgst_amount, :igst_amount, :round_off, :total_amount,
                0.00, :balance_amount, :payment_status, :status, :notes, :business_profile_snapshot
             )',
            [
                'customer_id' => $data['customer_id'],
                'invoice_number' => $data['invoice_number'],
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'],
                'customer_name_snapshot' => $data['customer_name_snapshot'],
                'customer_gstin_snapshot' => $data['customer_gstin_snapshot'],
                'customer_state_code_snapshot' => $data['customer_state_code_snapshot'],
                'subtotal' => $data['subtotal'],
                'discount_type' => $data['discount_type'],
                'discount_value' => $data['discount_value'],
                'discount_amount' => $data['discount_amount'],
                'taxable_amount' => $data['taxable_amount'],
                'cgst_amount' => $data['cgst_amount'],
                'sgst_amount' => $data['sgst_amount'],
                'igst_amount' => $data['igst_amount'],
                'round_off' => $data['round_off'],
                'total_amount' => $data['total_amount'],
                'balance_amount' => $data['total_amount'],
                'payment_status' => 'unpaid',
                'status' => $data['status'],
                'notes' => $data['notes'],
                'business_profile_snapshot' => $data['business_profile_snapshot'] ?? null,
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function updateHeader(int $id, array $data): void
    {
        $this->execute(
            'UPDATE invoices SET
                customer_id = :customer_id,
                invoice_date = :invoice_date,
                due_date = :due_date,
                supply_type = DEFAULT, is_tax_inclusive = 0,
                customer_name_snapshot = :customer_name_snapshot,
                customer_gstin_snapshot = :customer_gstin_snapshot,
                customer_state_code_snapshot = :customer_state_code_snapshot,
                subtotal = :subtotal,
                discount_type = :discount_type,
                discount_value = :discount_value,
                discount_amount = :discount_amount,
                taxable_amount = :taxable_amount,
                cgst_amount = :cgst_amount,
                sgst_amount = :sgst_amount,
                igst_amount = :igst_amount,
                round_off = :round_off,
                total_amount = :total_amount,
                balance_amount = :balance_amount,
                notes = :notes
             WHERE id = :id',
            [
                'id' => $id,
                'customer_id' => $data['customer_id'],
                'invoice_date' => $data['invoice_date'],
                'due_date' => $data['due_date'],
                'customer_name_snapshot' => $data['customer_name_snapshot'],
                'customer_gstin_snapshot' => $data['customer_gstin_snapshot'],
                'customer_state_code_snapshot' => $data['customer_state_code_snapshot'],
                'subtotal' => $data['subtotal'],
                'discount_type' => $data['discount_type'],
                'discount_value' => $data['discount_value'],
                'discount_amount' => $data['discount_amount'],
                'taxable_amount' => $data['taxable_amount'],
                'cgst_amount' => $data['cgst_amount'],
                'sgst_amount' => $data['sgst_amount'],
                'igst_amount' => $data['igst_amount'],
                'round_off' => $data['round_off'],
                'total_amount' => $data['total_amount'],
                'balance_amount' => $data['total_amount'],
                'notes' => $data['notes'],
            ]
        );
    }

    public function deleteItems(int $invoiceId): void
    {
        $this->execute('DELETE FROM invoice_items WHERE invoice_id = :invoice_id', ['invoice_id' => $invoiceId]);
    }

    public function insertItem(int $invoiceId, array $item): void
    {
        $this->execute(
            'INSERT INTO invoice_items (
                invoice_id, product_id, variant_id, product_name, sku, size_snapshot, colour_snapshot, hsn_code, unit_short_name,
                tax_type, is_tax_inclusive, quantity, unit_price, discount_percent, discount_amount,
                taxable_amount, gst_rate, cgst_rate, sgst_rate, igst_rate,
                cgst_amount, sgst_amount, igst_amount, line_total
             ) VALUES (
                :invoice_id, :product_id, :variant_id, :product_name, :sku, :size_snapshot, :colour_snapshot, :hsn_code, :unit_short_name,
                :tax_type, :is_tax_inclusive, :quantity, :unit_price, :discount_percent, :discount_amount,
                :taxable_amount, :gst_rate, :cgst_rate, :sgst_rate, :igst_rate,
                :cgst_amount, :sgst_amount, :igst_amount, :line_total
             )',
            [
                'invoice_id' => $invoiceId,
                'product_id' => $item['product_id'],
                'variant_id' => $item['variant_id'] ?? null,
                'product_name' => $item['product_name'],
                'sku' => $item['sku'],
                'size_snapshot' => $item['size_snapshot'] ?? null,
                'colour_snapshot' => $item['colour_snapshot'] ?? null,
                'hsn_code' => $item['hsn_code'],
                'unit_short_name' => $item['unit_short_name'],
                'tax_type' => $item['tax_type'],
                'is_tax_inclusive' => $item['is_tax_inclusive'] ? 1 : 0,
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'discount_percent' => $item['discount_percent'],
                'discount_amount' => $item['discount_amount'],
                'taxable_amount' => $item['taxable_amount'],
                'gst_rate' => $item['gst_rate'],
                'cgst_rate' => $item['cgst_rate'],
                'sgst_rate' => $item['sgst_rate'],
                'igst_rate' => $item['igst_rate'],
                'cgst_amount' => $item['cgst_amount'],
                'sgst_amount' => $item['sgst_amount'],
                'igst_amount' => $item['igst_amount'],
                'line_total' => $item['line_total'],
            ]
        );
    }

    /** Reprice a locked legacy draft without deleting or recreating its lines. */
    public function updateDraftLinePrice(int $invoiceId, array $item): void
    {
        $this->execute(
            "UPDATE invoice_items ii
             INNER JOIN invoices i ON i.id = ii.invoice_id
             SET ii.tax_type = 'non_gst', ii.is_tax_inclusive = 0,
                 ii.gst_rate = 0, ii.cgst_rate = 0, ii.sgst_rate = 0, ii.igst_rate = 0,
                 ii.cgst_amount = 0, ii.sgst_amount = 0, ii.igst_amount = 0,
                 ii.discount_amount = :discount, ii.taxable_amount = :net, ii.line_total = :total
             WHERE i.status = 'draft' AND i.id = :invoice_id AND ii.id = :id",
            [
                'invoice_id' => $invoiceId, 'id' => $item['id'],
                'discount' => $item['discount_amount'], 'net' => $item['taxable_amount'],
                'total' => $item['line_total'],
            ]
        );
    }

    public function markFinalized(int $id, string $invoiceNumber): void
    {
        $this->execute(
            "UPDATE invoices SET status = 'finalized', invoice_number = :invoice_number WHERE id = :id",
            ['id' => $id, 'invoice_number' => $invoiceNumber]
        );
    }

    public function markCancelled(int $id, ?string $reason): void
    {
        $this->execute(
            "UPDATE invoices SET status = 'cancelled', cancelled_at = NOW(), cancel_reason = :reason WHERE id = :id",
            ['id' => $id, 'reason' => $reason]
        );
    }
}
