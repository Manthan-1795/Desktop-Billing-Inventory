<?php

declare(strict_types=1);

namespace App\Models;

final class PurchaseRepository extends BaseRepository
{
    private const SORT_MAP = [
        'purchase_date' => 'pu.purchase_date',
        'purchase_number' => 'pu.purchase_number',
        'total_amount' => 'pu.total_amount',
        'created_at' => 'pu.created_at',
    ];

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}}
     */
    public function paginate(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(pu.purchase_number LIKE :s_num OR pu.supplier_invoice_number LIKE :s_sinv OR s.name LIKE :s_supp)';
            $term = '%' . $filters['search'] . '%';
            $params['s_num'] = $term;
            $params['s_sinv'] = $term;
            $params['s_supp'] = $term;
        }

        if (!empty($filters['supplier_id'])) {
            $where[] = 'pu.supplier_id = :supplier_id';
            $params['supplier_id'] = (int) $filters['supplier_id'];
        }

        if (!empty($filters['status'])) {
            $where[] = 'pu.status = :status';
            $params['status'] = $filters['status'];
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'pu.purchase_date >= :date_from';
            $params['date_from'] = $filters['date_from'];
        }

        if (!empty($filters['date_to'])) {
            $where[] = 'pu.purchase_date <= :date_to';
            $params['date_to'] = $filters['date_to'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $countRow = $this->fetchOne(
            "SELECT COUNT(*) AS total
             FROM purchases pu
             INNER JOIN suppliers s ON s.id = pu.supplier_id
             {$whereSql}",
            $params
        );
        $total = (int) ($countRow['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $sortCol = self::SORT_MAP[$filters['sort_by'] ?? 'purchase_date'] ?? 'pu.purchase_date';
        $sortDir = strtoupper((string) ($filters['sort_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';

        $items = $this->fetchAll(
            "SELECT
                pu.id,
                pu.supplier_id,
                s.name AS supplier_name,
                pu.purchase_number,
                pu.supplier_invoice_number,
                pu.purchase_date,
                pu.due_date,
                pu.supply_type,
                pu.subtotal,
                pu.discount_amount,
                pu.taxable_amount,
                (pu.cgst_amount + pu.sgst_amount + pu.igst_amount) AS gst_amount,
                pu.cgst_amount,
                pu.sgst_amount,
                pu.igst_amount,
                pu.round_off,
                pu.total_amount,
                pu.paid_amount,
                pu.balance_amount,
                pu.payment_status,
                pu.status,
                COALESCE(qty_agg.total_quantity, 0.000) AS total_quantity,
                pu.created_at
             FROM purchases pu
             INNER JOIN suppliers s ON s.id = pu.supplier_id
             LEFT JOIN (
                SELECT purchase_id, SUM(quantity) AS total_quantity
                FROM purchase_items
                GROUP BY purchase_id
             ) qty_agg ON qty_agg.purchase_id = pu.id
             {$whereSql}
             ORDER BY {$sortCol} {$sortDir}, pu.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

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

    /** Serialize invoice-number checks even if the supplier has no previous bills. */
    public function lockSupplier(int $supplierId): ?array
    {
        return $this->fetchOne(
            'SELECT id, is_active FROM suppliers WHERE id = :id FOR UPDATE',
            ['id' => $supplierId]
        );
    }

    public function findBillReference(int $supplierId, string $number, int $exceptId): ?array
    {
        return $this->fetchOne(
            "SELECT purchase_number FROM purchases
             WHERE supplier_id = :supplier AND TRIM(supplier_invoice_number) = :number
               AND id <> :except_id AND status <> 'cancelled'
             LIMIT 1 FOR UPDATE",
            ['supplier' => $supplierId, 'number' => $number, 'except_id' => $exceptId]
        );
    }

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT
                pu.*,
                s.name AS supplier_name,
                s.contact_person AS supplier_contact_person,
                s.phone AS supplier_phone,
                s.email AS supplier_email,
                s.gstin AS supplier_gstin,
                s.state_name AS supplier_state_name,
                s.state_code AS supplier_state_code,
                s.address AS supplier_address
             FROM purchases pu
             INNER JOIN suppliers s ON s.id = pu.supplier_id
             WHERE pu.id = :id",
            ['id' => $id]
        );
    }

    public function findByIdForUpdate(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM purchases WHERE id = :id FOR UPDATE',
            ['id' => $id]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getItems(int $purchaseId): array
    {
        return $this->fetchAll(
            'SELECT * FROM purchase_items WHERE purchase_id = :purchase_id ORDER BY id ASC',
            ['purchase_id' => $purchaseId]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getMovements(int $purchaseId): array
    {
        return $this->fetchAll(
            "SELECT sm.*, p.name AS product_name, p.sku AS product_sku
             FROM stock_movements sm
             INNER JOIN products p ON p.id = sm.product_id
             WHERE sm.reference_type = 'purchase' AND sm.reference_id = :purchase_id
             ORDER BY sm.id ASC",
            ['purchase_id' => $purchaseId]
        );
    }

    public function countCompletedPaymentsOrReturns(int $purchaseId): int
    {
        $payRow = $this->fetchOne(
            "SELECT COUNT(*) AS cnt FROM supplier_payments WHERE purchase_id = :id AND status = 'completed'",
            ['id' => $purchaseId]
        );
        $retRow = $this->fetchOne(
            "SELECT COUNT(*) AS cnt FROM purchase_returns WHERE purchase_id = :id AND status = 'completed'",
            ['id' => $purchaseId]
        );
        return (int) ($payRow['cnt'] ?? 0) + (int) ($retRow['cnt'] ?? 0);
    }

    public function getCompanyStateCode(): ?string
    {
        $row = $this->fetchOne('SELECT state_code FROM company_settings LIMIT 1');
        $code = $row['state_code'] ?? null;
        return is_string($code) && trim($code) !== '' ? trim($code) : null;
    }

    public function nextPurchaseNumber(): string
    {
        $settings = $this->fetchOne('SELECT id, purchase_prefix, next_purchase_number, number_padding FROM invoice_settings LIMIT 1 FOR UPDATE');
        if ($settings === null) {
            return 'PUR-' . gmdate('YmdHis');
        }

        $num = (int) $settings['next_purchase_number'];
        $padding = max(1, (int) $settings['number_padding']);
        $prefix = (string) $settings['purchase_prefix'];

        $this->execute(
            'UPDATE invoice_settings SET next_purchase_number = :next WHERE id = :id',
            ['next' => $num + 1, 'id' => (int) $settings['id']]
        );

        return $prefix . str_pad((string) $num, $padding, '0', STR_PAD_LEFT);
    }

    public function insertHeader(array $data): int
    {
        $this->execute(
            'INSERT INTO purchases (
                supplier_id, purchase_number, supplier_invoice_number, purchase_date, due_date,
                supply_type, is_tax_inclusive, subtotal, discount_amount, taxable_amount,
                cgst_amount, sgst_amount, igst_amount, round_off, total_amount,
                paid_amount, balance_amount, payment_status, status, notes
             ) VALUES (
                :supplier_id, :purchase_number, :supplier_invoice_number, :purchase_date, :due_date,
                :supply_type, :is_tax_inclusive, :subtotal, :discount_amount, :taxable_amount,
                :cgst_amount, :sgst_amount, :igst_amount, :round_off, :total_amount,
                0.00, :balance_amount, :payment_status, :status, :notes
             )',
            [
                'supplier_id' => $data['supplier_id'],
                'purchase_number' => $data['purchase_number'],
                'supplier_invoice_number' => $data['supplier_invoice_number'],
                'purchase_date' => $data['purchase_date'],
                'due_date' => $data['due_date'],
                'supply_type' => $data['supply_type'],
                'is_tax_inclusive' => $data['is_tax_inclusive'] ? 1 : 0,
                'subtotal' => $data['subtotal'],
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
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function updateHeader(int $id, array $data): void
    {
        $this->execute(
            'UPDATE purchases SET
                supplier_id = :supplier_id,
                supplier_invoice_number = :supplier_invoice_number,
                purchase_date = :purchase_date,
                due_date = :due_date,
                supply_type = :supply_type,
                is_tax_inclusive = :is_tax_inclusive,
                subtotal = :subtotal,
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
                'supplier_id' => $data['supplier_id'],
                'supplier_invoice_number' => $data['supplier_invoice_number'],
                'purchase_date' => $data['purchase_date'],
                'due_date' => $data['due_date'],
                'supply_type' => $data['supply_type'],
                'is_tax_inclusive' => $data['is_tax_inclusive'] ? 1 : 0,
                'subtotal' => $data['subtotal'],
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

    public function deleteItems(int $purchaseId): void
    {
        $this->execute('DELETE FROM purchase_items WHERE purchase_id = :purchase_id', ['purchase_id' => $purchaseId]);
    }

    public function insertItem(int $purchaseId, array $item): void
    {
        $this->execute(
            'INSERT INTO purchase_items (
                purchase_id, product_id, variant_id, product_name, sku, size_snapshot, colour_snapshot, hsn_code, unit_short_name,
                quantity, unit_cost, discount_percent, discount_amount, taxable_amount,
                gst_rate, cgst_rate, sgst_rate, igst_rate,
                cgst_amount, sgst_amount, igst_amount, line_total
             ) VALUES (
                :purchase_id, :product_id, :variant_id, :product_name, :sku, :size_snapshot, :colour_snapshot, :hsn_code, :unit_short_name,
                :quantity, :unit_cost, :discount_percent, :discount_amount, :taxable_amount,
                :gst_rate, :cgst_rate, :sgst_rate, :igst_rate,
                :cgst_amount, :sgst_amount, :igst_amount, :line_total
             )',
            [
                'purchase_id' => $purchaseId,
                'product_id' => $item['product_id'],
                'variant_id' => $item['variant_id'] ?? null,
                'product_name' => $item['product_name'],
                'sku' => $item['sku'],
                'size_snapshot' => $item['size_snapshot'] ?? null,
                'colour_snapshot' => $item['colour_snapshot'] ?? null,
                'hsn_code' => $item['hsn_code'],
                'unit_short_name' => $item['unit_short_name'],
                'quantity' => $item['quantity'],
                'unit_cost' => $item['unit_price'],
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

    public function updateStatus(int $id, string $status): void
    {
        $this->execute(
            'UPDATE purchases SET status = :status WHERE id = :id',
            ['id' => $id, 'status' => $status]
        );
    }
}
