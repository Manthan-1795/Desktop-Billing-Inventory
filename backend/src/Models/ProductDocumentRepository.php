<?php

declare(strict_types=1);

namespace App\Models;

final class ProductDocumentRepository extends BaseRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function findByProductId(int $productId): array
    {
        return $this->fetchAll(
            'SELECT id, product_id, display_name, original_filename, stored_filename, category, mime_type, file_size, created_at, updated_at
             FROM product_documents
             WHERE product_id = :product_id
             ORDER BY created_at DESC, id DESC',
            ['product_id' => $productId]
        );
    }

    public function findById(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT id, product_id, display_name, original_filename, stored_filename, category, mime_type, file_size, created_at, updated_at
             FROM product_documents
             WHERE id = :id',
            ['id' => $id]
        );
    }

    public function create(array $data): int
    {
        $this->execute(
            'INSERT INTO product_documents (
                product_id, display_name, original_filename, stored_filename, category, mime_type, file_size
             ) VALUES (
                :product_id, :display_name, :original_filename, :stored_filename, :category, :mime_type, :file_size
             )',
            [
                'product_id' => $data['product_id'],
                'display_name' => $data['display_name'],
                'original_filename' => $data['original_filename'],
                'stored_filename' => $data['stored_filename'],
                'category' => $data['category'],
                'mime_type' => $data['mime_type'],
                'file_size' => $data['file_size'],
            ]
        );
        return (int) $this->db()->lastInsertId();
    }

    public function updateMeta(int $id, string $displayName, string $category): void
    {
        $this->execute(
            'UPDATE product_documents
             SET display_name = :display_name, category = :category
             WHERE id = :id',
            [
                'id' => $id,
                'display_name' => $displayName,
                'category' => $category,
            ]
        );
    }

    public function replaceFile(int $id, array $data): void
    {
        $this->execute(
            'UPDATE product_documents
             SET original_filename = :original_filename,
                 stored_filename = :stored_filename,
                 mime_type = :mime_type,
                 file_size = :file_size
             WHERE id = :id',
            [
                'id' => $id,
                'original_filename' => $data['original_filename'],
                'stored_filename' => $data['stored_filename'],
                'mime_type' => $data['mime_type'],
                'file_size' => $data['file_size'],
            ]
        );
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM product_documents WHERE id = :id', ['id' => $id]);
    }
}
