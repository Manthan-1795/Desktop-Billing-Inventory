<?php

declare(strict_types=1);

namespace App\Models;

final class SupplierRepository extends BaseRepository
{
    private const SORT_MAP = [
        'name' => 's.name',
        'created_at' => 's.created_at',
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
            $where[] = '(s.name LIKE :s_name OR s.contact_person LIKE :s_contact OR s.phone LIKE :s_phone OR s.email LIKE :s_email OR s.gstin LIKE :s_gstin)';
            $term = '%' . $filters['search'] . '%';
            $params['s_name'] = $term;
            $params['s_contact'] = $term;
            $params['s_phone'] = $term;
            $params['s_email'] = $term;
            $params['s_gstin'] = $term;
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== null) {
            $where[] = 's.is_active = :is_active';
            $params['is_active'] = (int) $filters['is_active'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $countRow = $this->fetchOne(
            "SELECT COUNT(*) AS total FROM suppliers s {$whereSql}",
            $params
        );
        $total = (int) ($countRow['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $sortCol = self::SORT_MAP[$filters['sort_by'] ?? 'name'] ?? 's.name';
        $sortDir = strtoupper((string) ($filters['sort_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

        $items = $this->fetchAll(
            "SELECT
                s.id,
                s.name,
                s.contact_person,
                s.phone,
                s.email,
                s.gstin,
                s.state_name,
                s.state_code,
                s.address,
                s.is_active,
                s.notes,
                s.created_at,
                s.updated_at,
                COALESCE(bal.outstanding_balance, 0.00) AS outstanding_balance
             FROM suppliers s
             LEFT JOIN (
                SELECT
                    pu.supplier_id,
                    COALESCE(SUM(GREATEST(pu.total_amount - COALESCE(sp.paid_total, 0.00) - COALESCE(pr.returned_total, 0.00), 0.00)), 0.00) AS outstanding_balance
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
                WHERE pu.status = 'received'
                GROUP BY pu.supplier_id
             ) bal ON bal.supplier_id = s.id
             {$whereSql}
             ORDER BY {$sortCol} {$sortDir}, s.id DESC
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
                s.*,
                COALESCE((
                    SELECT SUM(GREATEST(pu.total_amount - COALESCE(sp.paid_total, 0.00) - COALESCE(pr.returned_total, 0.00), 0.00))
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
                    WHERE pu.supplier_id = s.id AND pu.status = 'received'
                ), 0.00) AS outstanding_balance
             FROM suppliers s
             WHERE s.id = :id",
            ['id' => $id]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentPurchases(int $supplierId, int $limit = 5): array
    {
        return $this->fetchAll(
            "SELECT id, purchase_number, supplier_invoice_number, purchase_date, total_amount, paid_amount, balance_amount, payment_status, status
             FROM purchases
             WHERE supplier_id = :supplier_id AND status != 'draft'
             ORDER BY purchase_date DESC, id DESC
             LIMIT " . max(1, min(20, $limit)),
            ['supplier_id' => $supplierId]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRecentPayments(int $supplierId, int $limit = 5): array
    {
        return $this->fetchAll(
            "SELECT id, purchase_id, payment_number, payment_date, amount, payment_method, reference_number, status
             FROM supplier_payments
             WHERE supplier_id = :supplier_id
             ORDER BY payment_date DESC, id DESC
             LIMIT " . max(1, min(20, $limit)),
            ['supplier_id' => $supplierId]
        );
    }

    public function existsByGstin(string $gstin, ?int $excludeId = null): bool
    {
        $sql = $excludeId !== null
            ? 'SELECT id FROM suppliers WHERE UPPER(gstin) = UPPER(:gstin) AND id != :id LIMIT 1'
            : 'SELECT id FROM suppliers WHERE UPPER(gstin) = UPPER(:gstin) LIMIT 1';
        $params = $excludeId !== null ? ['gstin' => $gstin, 'id' => $excludeId] : ['gstin' => $gstin];
        return $this->fetchOne($sql, $params) !== null;
    }

    public function existsByEmail(string $email, ?int $excludeId = null): bool
    {
        $sql = $excludeId !== null
            ? 'SELECT id FROM suppliers WHERE LOWER(email) = LOWER(:email) AND id != :id LIMIT 1'
            : 'SELECT id FROM suppliers WHERE LOWER(email) = LOWER(:email) LIMIT 1';
        $params = $excludeId !== null ? ['email' => $email, 'id' => $excludeId] : ['email' => $email];
        return $this->fetchOne($sql, $params) !== null;
    }

    public function create(array $data): int
    {
        $this->execute(
            'INSERT INTO suppliers (
                name, contact_person, phone, email, gstin, state_name, state_code,
                address, is_active, notes
             ) VALUES (
                :name, :contact_person, :phone, :email, :gstin, :state_name, :state_code,
                :address, :is_active, :notes
             )',
            [
                'name' => $data['name'],
                'contact_person' => $data['contact_person'],
                'phone' => $data['phone'],
                'email' => $data['email'],
                'gstin' => $data['gstin'],
                'state_name' => $data['state_name'],
                'state_code' => $data['state_code'],
                'address' => $data['address'],
                'is_active' => $data['is_active'] ? 1 : 0,
                'notes' => $data['notes'],
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $this->execute(
            'UPDATE suppliers SET
                name = :name,
                contact_person = :contact_person,
                phone = :phone,
                email = :email,
                gstin = :gstin,
                state_name = :state_name,
                state_code = :state_code,
                address = :address,
                is_active = :is_active,
                notes = :notes
             WHERE id = :id',
            [
                'id' => $id,
                'name' => $data['name'],
                'contact_person' => $data['contact_person'],
                'phone' => $data['phone'],
                'email' => $data['email'],
                'gstin' => $data['gstin'],
                'state_name' => $data['state_name'],
                'state_code' => $data['state_code'],
                'address' => $data['address'],
                'is_active' => $data['is_active'] ? 1 : 0,
                'notes' => $data['notes'],
            ]
        );
    }

    public function updateStatus(int $id, bool $isActive): void
    {
        $this->execute(
            'UPDATE suppliers SET is_active = :is_active WHERE id = :id',
            ['id' => $id, 'is_active' => $isActive ? 1 : 0]
        );
    }
}
