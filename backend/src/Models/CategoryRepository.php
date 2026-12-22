<?php

declare(strict_types=1);

namespace App\Models;

final class CategoryRepository extends BaseRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(string $search = '', ?int $isActive = null): array
    {
        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = '(c.name LIKE :search OR c.description LIKE :search_desc)';
            $params['search'] = '%' . $search . '%';
            $params['search_desc'] = '%' . $search . '%';
        }

        if ($isActive !== null) {
            $where[] = 'c.is_active = :is_active';
            $params['is_active'] = $isActive;
        }

        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        return $this->fetchAll(
            "SELECT
                c.id,
                c.name,
                c.description,
                c.is_active,
                c.created_at,
                c.updated_at,
                COUNT(p.id) AS product_count
             FROM categories c
             LEFT JOIN products p ON p.category_id = c.id
             {$whereSql}
             GROUP BY c.id
             ORDER BY c.name ASC",
            $params
        );
    }

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT
                c.id,
                c.name,
                c.description,
                c.is_active,
                c.created_at,
                c.updated_at,
                COUNT(p.id) AS product_count
             FROM categories c
             LEFT JOIN products p ON p.category_id = c.id
             WHERE c.id = :id
             GROUP BY c.id",
            ['id' => $id]
        );
    }

    public function existsByName(string $name, ?int $excludeId = null): bool
    {
        if ($excludeId !== null) {
            $row = $this->fetchOne(
                'SELECT id FROM categories WHERE LOWER(name) = LOWER(:name) AND id != :id LIMIT 1',
                ['name' => $name, 'id' => $excludeId]
            );
        } else {
            $row = $this->fetchOne(
                'SELECT id FROM categories WHERE LOWER(name) = LOWER(:name) LIMIT 1',
                ['name' => $name]
            );
        }
        return $row !== null;
    }

    public function countProducts(int $id): int
    {
        $row = $this->fetchOne(
            'SELECT COUNT(*) AS cnt FROM products WHERE category_id = :id',
            ['id' => $id]
        );
        return (int) ($row['cnt'] ?? 0);
    }

    public function create(array $data): int
    {
        $this->execute(
            'INSERT INTO categories (name, description, is_active) VALUES (:name, :description, :is_active)',
            [
                'name' => $data['name'],
                'description' => $data['description'],
                'is_active' => $data['is_active'] ? 1 : 0,
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $this->execute(
            'UPDATE categories SET name = :name, description = :description, is_active = :is_active WHERE id = :id',
            [
                'id' => $id,
                'name' => $data['name'],
                'description' => $data['description'],
                'is_active' => $data['is_active'] ? 1 : 0,
            ]
        );
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM categories WHERE id = :id', ['id' => $id]);
    }
}
