<?php

declare(strict_types=1);

namespace App\Models;

final class UnitRepository extends BaseRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(?int $isActive = null): array
    {
        $conditions = ["LOWER(u.short_name) = 'pcs'"];
        $params = [];
        if ($isActive !== null) {
            $conditions[] = 'u.is_active = :is_active';
            $params['is_active'] = $isActive;
        }
        $where = 'WHERE ' . implode(' AND ', $conditions);

        return $this->fetchAll(
            "SELECT
                u.id,
                u.name,
                u.short_name,
                u.allow_decimal,
                u.is_active,
                u.created_at,
                u.updated_at,
                COUNT(p.id) AS product_count
             FROM units u
             LEFT JOIN products p ON p.unit_id = u.id
             {$where}
             GROUP BY u.id
             ORDER BY u.name ASC",
            $params
        );
    }

    public function findPiecesUnit(): ?array
    {
        return $this->fetchOne(
            "SELECT
                u.id,
                u.name,
                u.short_name,
                u.allow_decimal,
                u.is_active,
                u.created_at,
                u.updated_at
             FROM units u
             WHERE LOWER(u.short_name) = 'pcs'
             ORDER BY u.id ASC
             LIMIT 1"
        );
    }

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            "SELECT
                u.id,
                u.name,
                u.short_name,
                u.allow_decimal,
                u.is_active,
                u.created_at,
                u.updated_at,
                COUNT(p.id) AS product_count
             FROM units u
             LEFT JOIN products p ON p.unit_id = u.id
             WHERE u.id = :id
             GROUP BY u.id",
            ['id' => $id]
        );
    }

    public function existsByNameOrShortName(string $name, string $shortName, ?int $excludeId = null): ?string
    {
        if ($excludeId !== null) {
            $row = $this->fetchOne(
                'SELECT name, short_name FROM units WHERE (LOWER(name) = LOWER(:name) OR LOWER(short_name) = LOWER(:short_name)) AND id != :id LIMIT 1',
                ['name' => $name, 'short_name' => $shortName, 'id' => $excludeId]
            );
        } else {
            $row = $this->fetchOne(
                'SELECT name, short_name FROM units WHERE LOWER(name) = LOWER(:name) OR LOWER(short_name) = LOWER(:short_name) LIMIT 1',
                ['name' => $name, 'short_name' => $shortName]
            );
        }

        if ($row === null) {
            return null;
        }
        if (strtolower((string) $row['name']) === strtolower($name)) {
            return 'name';
        }
        return 'short_name';
    }

    public function countProducts(int $id): int
    {
        $row = $this->fetchOne('SELECT COUNT(*) AS cnt FROM products WHERE unit_id = :id', ['id' => $id]);
        return (int) ($row['cnt'] ?? 0);
    }

    public function create(array $data): int
    {
        $this->execute(
            'INSERT INTO units (name, short_name, allow_decimal, is_active) VALUES (:name, :short_name, :allow_decimal, :is_active)',
            [
                'name' => $data['name'],
                'short_name' => $data['short_name'],
                'allow_decimal' => $data['allow_decimal'] ? 1 : 0,
                'is_active' => $data['is_active'] ? 1 : 0,
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function update(int $id, array $data): void
    {
        $this->execute(
            'UPDATE units SET name = :name, short_name = :short_name, allow_decimal = :allow_decimal, is_active = :is_active WHERE id = :id',
            [
                'id' => $id,
                'name' => $data['name'],
                'short_name' => $data['short_name'],
                'allow_decimal' => $data['allow_decimal'] ? 1 : 0,
                'is_active' => $data['is_active'] ? 1 : 0,
            ]
        );
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM units WHERE id = :id', ['id' => $id]);
    }
}
