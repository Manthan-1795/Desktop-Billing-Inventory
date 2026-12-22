<?php

declare(strict_types=1);

namespace App\Models;

final class ExpenseRepository extends BaseRepository
{
    public function listCategories(): array
    {
        return $this->fetchAll('SELECT * FROM expense_categories WHERE is_active = 1 ORDER BY name ASC');
    }

    public function categoryExists(int $id): bool
    {
        return $this->fetchOne('SELECT id FROM expense_categories WHERE id = :id LIMIT 1', ['id' => $id]) !== null;
    }

    public function paginate(array $filters): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(e.expense_number LIKE :s_num OR e.title LIKE :s_title OR e.vendor_name LIKE :s_vendor OR e.reference_number LIKE :s_ref)';
            $term = '%' . $filters['search'] . '%';
            $params['s_num'] = $term;
            $params['s_title'] = $term;
            $params['s_vendor'] = $term;
            $params['s_ref'] = $term;
        }
        if (!empty($filters['expense_category_id'])) {
            $where[] = 'e.expense_category_id = :cat_id';
            $params['cat_id'] = (int) $filters['expense_category_id'];
        }
        if (!empty($filters['payment_method'])) {
            $where[] = 'e.payment_method = :method';
            $params['method'] = $filters['payment_method'];
        }
        if (!empty($filters['date_from'])) {
            $where[] = 'e.expense_date >= :date_from';
            $params['date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $where[] = 'e.expense_date <= :date_to';
            $params['date_to'] = $filters['date_to'];
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $total = (int) (($this->fetchOne("SELECT COUNT(*) AS total FROM expenses e {$whereSql}", $params))['total'] ?? 0);

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $items = $this->fetchAll(
            "SELECT e.*, ec.name AS category_name
             FROM expenses e
             INNER JOIN expense_categories ec ON ec.id = e.expense_category_id
             {$whereSql}
             ORDER BY e.expense_date DESC, e.id DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages]];
    }

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT e.*, ec.name AS category_name
             FROM expenses e
             INNER JOIN expense_categories ec ON ec.id = e.expense_category_id
             WHERE e.id = :id",
            ['id' => $id]
        );
    }

    public function create(array $data): int
    {
        $this->execute(
            'INSERT INTO expenses (
                expense_category_id, expense_number, expense_date, title, vendor_name,
                amount, gst_amount, total_amount, payment_method, reference_number, notes, status
             ) VALUES (
                :expense_category_id, :expense_number, :expense_date, :title, :vendor_name,
                :amount, :gst_amount, :total_amount, :payment_method, :reference_number, :notes, :status
             )',
            [
                'expense_category_id' => $data['expense_category_id'],
                'expense_number' => $data['expense_number'],
                'expense_date' => $data['expense_date'],
                'title' => $data['title'],
                'vendor_name' => $data['vendor_name'],
                'amount' => $data['amount'],
                'gst_amount' => $data['gst_amount'],
                'total_amount' => $data['total_amount'],
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'],
                'notes' => $data['notes'],
                'status' => 'recorded',
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $this->execute(
            'UPDATE expenses SET
                expense_category_id = :expense_category_id,
                expense_date = :expense_date,
                title = :title,
                vendor_name = :vendor_name,
                amount = :amount,
                gst_amount = :gst_amount,
                total_amount = :total_amount,
                payment_method = :payment_method,
                reference_number = :reference_number,
                notes = :notes
             WHERE id = :id',
            [
                'id' => $id,
                'expense_category_id' => $data['expense_category_id'],
                'expense_date' => $data['expense_date'],
                'title' => $data['title'],
                'vendor_name' => $data['vendor_name'],
                'amount' => $data['amount'],
                'gst_amount' => $data['gst_amount'],
                'total_amount' => $data['total_amount'],
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'],
                'notes' => $data['notes'],
            ]
        );
    }
}
