<?php

declare(strict_types=1);

namespace App\Models;

final class CustomerRepository extends BaseRepository
{
    private const SORT_MAP = [
        'name' => 'c.name',
        'created_at' => 'c.created_at',
        'outstanding_balance' => 'outstanding_balance',
    ];

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, total_pages: int}}
     */
    public function paginate(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(c.name LIKE :s_name OR c.phone LIKE :s_phone OR c.email LIKE :s_email OR c.gstin LIKE :s_gstin)';
            $term = '%' . $filters['search'] . '%';
            $params['s_name'] = $term;
            $params['s_phone'] = $term;
            $params['s_email'] = $term;
            $params['s_gstin'] = $term;
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== null) {
            $where[] = 'c.is_active = :is_active';
            $params['is_active'] = (int) $filters['is_active'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $countRow = $this->fetchOne(
            "SELECT COUNT(*) AS total FROM customers c {$whereSql}",
            $params
        );
        $total = (int) ($countRow['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $sortCol = self::SORT_MAP[$filters['sort_by'] ?? 'name'] ?? 'c.name';
        $sortDir = strtoupper((string) ($filters['sort_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

        $items = $this->fetchAll(
            "SELECT
                c.id,
                c.name,
                c.phone,
                c.email,
                c.gstin,
                c.state_name,
                c.state_code,
                c.billing_address,
                c.shipping_address,
                c.is_active,
                c.notes,
                c.created_at,
                c.updated_at,
                COALESCE(bal.outstanding_balance, 0.00) AS outstanding_balance
             FROM customers c
             LEFT JOIN (
                SELECT
                    i.customer_id,
                    COALESCE(SUM(GREATEST(i.total_amount - COALESCE(p.paid_total, 0.00) - COALESCE(sr.returned_total, 0.00), 0.00)), 0.00) AS outstanding_balance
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
                WHERE i.status = 'finalized' AND i.customer_id IS NOT NULL
                GROUP BY i.customer_id
             ) bal ON bal.customer_id = c.id
             {$whereSql}
             ORDER BY {$sortCol} {$sortDir}, c.id DESC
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

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT
                c.*,
                COALESCE((
                    SELECT SUM(GREATEST(i.total_amount - COALESCE(p.paid_total, 0.00) - COALESCE(sr.returned_total, 0.00), 0.00))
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
                    WHERE i.customer_id = c.id AND i.status = 'finalized'
                ), 0.00) AS outstanding_balance
             FROM customers c
             WHERE c.id = :id",
            ['id' => $id]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentInvoices(int $customerId, int $limit = 5): array
    {
        return $this->fetchAll(
            "SELECT id, invoice_number, invoice_date, total_amount, paid_amount, balance_amount, payment_status, status
             FROM invoices
             WHERE customer_id = :customer_id AND status != 'draft'
             ORDER BY invoice_date DESC, id DESC
             LIMIT " . max(1, min(20, $limit)),
            ['customer_id' => $customerId]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentPayments(int $customerId, int $limit = 5): array
    {
        return $this->fetchAll(
            "SELECT id, invoice_id, payment_number, payment_date, amount, payment_method, reference_number, status
             FROM payments
             WHERE customer_id = :customer_id
             ORDER BY payment_date DESC, id DESC
             LIMIT " . max(1, min(20, $limit)),
            ['customer_id' => $customerId]
        );
    }

    public function existsByGstin(string $gstin, ?int $excludeId = null): bool
    {
        $sql = $excludeId !== null
            ? 'SELECT id FROM customers WHERE UPPER(gstin) = UPPER(:gstin) AND id != :id LIMIT 1'
            : 'SELECT id FROM customers WHERE UPPER(gstin) = UPPER(:gstin) LIMIT 1';
        $params = $excludeId !== null ? ['gstin' => $gstin, 'id' => $excludeId] : ['gstin' => $gstin];
        return $this->fetchOne($sql, $params) !== null;
    }

    public function existsByEmail(string $email, ?int $excludeId = null): bool
    {
        $sql = $excludeId !== null
            ? 'SELECT id FROM customers WHERE LOWER(email) = LOWER(:email) AND id != :id LIMIT 1'
            : 'SELECT id FROM customers WHERE LOWER(email) = LOWER(:email) LIMIT 1';
        $params = $excludeId !== null ? ['email' => $email, 'id' => $excludeId] : ['email' => $email];
        return $this->fetchOne($sql, $params) !== null;
    }

    public function create(array $data): int
    {
        $this->execute(
            'INSERT INTO customers (
                name, phone, email, gstin, state_name, state_code,
                billing_address, shipping_address, is_active, notes
             ) VALUES (
                :name, :phone, :email, :gstin, :state_name, :state_code,
                :billing_address, :shipping_address, :is_active, :notes
             )',
            [
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'],
                'gstin' => $data['gstin'],
                'state_name' => $data['state_name'],
                'state_code' => $data['state_code'],
                'billing_address' => $data['billing_address'],
                'shipping_address' => $data['shipping_address'],
                'is_active' => $data['is_active'] ? 1 : 0,
                'notes' => $data['notes'],
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $this->execute(
            'UPDATE customers SET
                name = :name,
                phone = :phone,
                email = :email,
                gstin = :gstin,
                state_name = :state_name,
                state_code = :state_code,
                billing_address = :billing_address,
                shipping_address = :shipping_address,
                is_active = :is_active,
                notes = :notes
             WHERE id = :id',
            [
                'id' => $id,
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'],
                'gstin' => $data['gstin'],
                'state_name' => $data['state_name'],
                'state_code' => $data['state_code'],
                'billing_address' => $data['billing_address'],
                'shipping_address' => $data['shipping_address'],
                'is_active' => $data['is_active'] ? 1 : 0,
                'notes' => $data['notes'],
            ]
        );
    }

    public function updateStatus(int $id, bool $isActive): void
    {
        $this->execute(
            'UPDATE customers SET is_active = :is_active WHERE id = :id',
            ['id' => $id, 'is_active' => $isActive ? 1 : 0]
        );
    }
}
