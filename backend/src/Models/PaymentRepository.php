<?php

declare(strict_types=1);

namespace App\Models;

final class PaymentRepository extends BaseRepository
{
    public function paginateCustomerPayments(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(p.payment_number LIKE :s_pnum OR p.reference_number LIKE :s_ref OR i.invoice_number LIKE :s_inum OR COALESCE(c.name, i.customer_name_snapshot) LIKE :s_cname)';
            $term = '%' . $filters['search'] . '%';
            $params['s_pnum'] = $term;
            $params['s_ref'] = $term;
            $params['s_inum'] = $term;
            $params['s_cname'] = $term;
        }
        if (!empty($filters['payment_method'])) {
            $where[] = 'p.payment_method = :method';
            $params['method'] = $filters['payment_method'];
        }
        if (!empty($filters['status'])) {
            $where[] = 'p.status = :status';
            $params['status'] = $filters['status'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'p.payment_date >= :date_from';
            $params['date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'p.payment_date <= :date_to';
            $params['date_to'] = $filters['date_to'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $total = (int) (($this->fetchOne(
            "SELECT COUNT(*) AS total FROM payments p INNER JOIN invoices i ON i.id = p.invoice_id LEFT JOIN customers c ON c.id = p.customer_id {$whereSql}",
            $params
        ))['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $items = $this->fetchAll(
            "SELECT p.*, i.invoice_number, COALESCE(c.name, i.customer_name_snapshot) AS customer_name
             FROM payments p
             INNER JOIN invoices i ON i.id = p.invoice_id
             LEFT JOIN customers c ON c.id = p.customer_id
             {$whereSql}
             ORDER BY p.payment_date DESC, p.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages]];
    }

    public function paginateSupplierPayments(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(sp.payment_number LIKE :s_pnum OR sp.reference_number LIKE :s_ref OR pu.purchase_number LIKE :s_punum OR s.name LIKE :s_sname)';
            $term = '%' . $filters['search'] . '%';
            $params['s_pnum'] = $term;
            $params['s_ref'] = $term;
            $params['s_punum'] = $term;
            $params['s_sname'] = $term;
        }
        if (!empty($filters['payment_method'])) {
            $where[] = 'sp.payment_method = :method';
            $params['method'] = $filters['payment_method'];
        }
        if (!empty($filters['status'])) {
            $where[] = 'sp.status = :status';
            $params['status'] = $filters['status'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'sp.payment_date >= :date_from';
            $params['date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'sp.payment_date <= :date_to';
            $params['date_to'] = $filters['date_to'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $total = (int) (($this->fetchOne(
            "SELECT COUNT(*) AS total FROM supplier_payments sp INNER JOIN suppliers s ON s.id = sp.supplier_id LEFT JOIN purchases pu ON pu.id = sp.purchase_id {$whereSql}",
            $params
        ))['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $items = $this->fetchAll(
            "SELECT sp.*, pu.purchase_number, s.name AS supplier_name
             FROM supplier_payments sp
             INNER JOIN suppliers s ON s.id = sp.supplier_id
             LEFT JOIN purchases pu ON pu.id = sp.purchase_id
             {$whereSql}
             ORDER BY sp.payment_date DESC, sp.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages]];
    }

    public function findCustomerPaymentById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT p.*, i.invoice_number, COALESCE(c.name, i.customer_name_snapshot) AS customer_name
             FROM payments p
             INNER JOIN invoices i ON i.id = p.invoice_id
             LEFT JOIN customers c ON c.id = p.customer_id
             WHERE p.id = :id",
            ['id' => $id]
        );
    }

    public function findCustomerPaymentForUpdate(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM payments WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    public function findSupplierPaymentById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT sp.*, pu.purchase_number, s.name AS supplier_name
             FROM supplier_payments sp
             INNER JOIN suppliers s ON s.id = sp.supplier_id
             LEFT JOIN purchases pu ON pu.id = sp.purchase_id
             WHERE sp.id = :id",
            ['id' => $id]
        );
    }

    public function findSupplierPaymentForUpdate(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM supplier_payments WHERE id = :id FOR UPDATE', ['id' => $id]);
    }

    public function getCompletedInvoicePaymentsSum(int $invoiceId): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(amount), 0.00) AS total FROM payments WHERE invoice_id = :id AND status = 'completed'",
            ['id' => $invoiceId]
        );
        return number_format((float) ($row['total'] ?? 0), 2, '.', '');
    }

    public function getCompletedSalesReturnsSum(int $invoiceId): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(total_amount), 0.00) AS total FROM sales_returns WHERE invoice_id = :id AND status = 'completed'",
            ['id' => $invoiceId]
        );
        return number_format((float) ($row['total'] ?? 0), 2, '.', '');
    }

    public function getCompletedPurchasePaymentsSum(int $purchaseId): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(amount), 0.00) AS total FROM supplier_payments WHERE purchase_id = :id AND status = 'completed'",
            ['id' => $purchaseId]
        );
        return number_format((float) ($row['total'] ?? 0), 2, '.', '');
    }

    public function getCompletedPurchaseReturnsSum(int $purchaseId): string
    {
        $row = $this->fetchOne(
            "SELECT COALESCE(SUM(total_amount), 0.00) AS total FROM purchase_returns WHERE purchase_id = :id AND status = 'completed'",
            ['id' => $purchaseId]
        );
        return number_format((float) ($row['total'] ?? 0), 2, '.', '');
    }

    public function insertCustomerPayment(array $data): int
    {
        $this->execute(
            'INSERT INTO payments (invoice_id, customer_id, payment_number, payment_date, amount, payment_method, reference_number, notes, status)
             VALUES (:invoice_id, :customer_id, :payment_number, :payment_date, :amount, :payment_method, :reference_number, :notes, :status)',
            [
                'invoice_id' => $data['invoice_id'],
                'customer_id' => $data['customer_id'],
                'payment_number' => $data['payment_number'],
                'payment_date' => $data['payment_date'],
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'],
                'notes' => $data['notes'],
                'status' => 'completed',
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function insertSupplierPayment(array $data): int
    {
        $this->execute(
            'INSERT INTO supplier_payments (supplier_id, purchase_id, payment_number, payment_date, amount, payment_method, reference_number, notes, status)
             VALUES (:supplier_id, :purchase_id, :payment_number, :payment_date, :amount, :payment_method, :reference_number, :notes, :status)',
            [
                'supplier_id' => $data['supplier_id'],
                'purchase_id' => $data['purchase_id'],
                'payment_number' => $data['payment_number'],
                'payment_date' => $data['payment_date'],
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'],
                'notes' => $data['notes'],
                'status' => 'completed',
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function markCustomerPaymentReversed(int $id): void
    {
        $this->execute("UPDATE payments SET status = 'reversed' WHERE id = :id", ['id' => $id]);
    }

    public function markSupplierPaymentReversed(int $id): void
    {
        $this->execute("UPDATE supplier_payments SET status = 'reversed' WHERE id = :id", ['id' => $id]);
    }

    public function syncInvoicePaymentState(int $invoiceId, string $paidAmount, string $balanceAmount, string $paymentStatus): void
    {
        $this->execute(
            'UPDATE invoices SET paid_amount = :paid_amount, balance_amount = :balance_amount, payment_status = :payment_status WHERE id = :id',
            [
                'id' => $invoiceId,
                'paid_amount' => $paidAmount,
                'balance_amount' => $balanceAmount,
                'payment_status' => $paymentStatus,
            ]
        );
    }

    public function syncPurchasePaymentState(int $purchaseId, string $paidAmount, string $balanceAmount, string $paymentStatus): void
    {
        $this->execute(
            'UPDATE purchases SET paid_amount = :paid_amount, balance_amount = :balance_amount, payment_status = :payment_status WHERE id = :id',
            [
                'id' => $purchaseId,
                'paid_amount' => $paidAmount,
                'balance_amount' => $balanceAmount,
                'payment_status' => $paymentStatus,
            ]
        );
    }
}
