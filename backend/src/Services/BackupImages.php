<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\BadRequestException;
use PDO;

/** Match product records to the files in this backup, never to unrelated files in AppData. */
final class BackupImages
{
    /** Read just the image references in the application's SQL dump, without executing it. */
    public static function references(array $statements): array
    {
        $refs = [];
        foreach ($statements as $sql) {
            if (!preg_match('/^INSERT\s+INTO\s+\x60products\x60\s*\(([^)]+)\)\s*VALUES\s*/i', $sql, $m)) {
                continue;
            }
            $cols = array_map(static fn ($c) => trim($c, " \t\r\n\x60"), explode(',', $m[1]));
            $id = array_search('id', $cols, true);
            $image = array_search('image_path', $cols, true);
            if ($id === false) {
                throw new BadRequestException('Cannot identify products in this backup.');
            }
            // Quoted descriptions can contain commas, escaped quotes, parentheses and newlines.
            $pos = strlen($m[0]);
            while ($pos < strlen($sql)) {
                if (!preg_match('/\G\s*\(\s*/', $sql, $open, 0, $pos)) {
                    throw new BadRequestException('Invalid product row in backup.');
                }
                $pos += strlen($open[0]);
                $row = [];
                foreach ($cols as $i => $_) {
                    if (!preg_match("~\\G('(?:[^'\\\\]++|\\\\.|'')*+'|NULL|[-+0-9.eE]+)\\s*([,)])\\s*~s", $sql, $v, 0, $pos)
                        || $v[2] !== ($i === count($cols) - 1 ? ')' : ',')) {
                        throw new BadRequestException('Cannot verify product image references in backup.');
                    }
                    $pos += strlen($v[0]);
                    if ($i === $id || $i === $image) {
                        $row[$i] = $v[1] === 'NULL' ? null : trim($v[1], "'");
                    }
                }
                $refs[(int) $row[$id]] = $image === false ? null : $row[$image];
                if ($pos < strlen($sql) && $sql[$pos++] !== ',') {
                    throw new BadRequestException('Invalid product row separator in backup.');
                }
            }
        }
        return $refs;
    }

    /** @param array<int,?string> $refs Product ID to filename. @param array<string,string> $images Filename to digest. */
    public static function report(array $refs, array $images, int $relinked = 0): array
    {
        $linked = 0;
        $missing = [];
        $unused = $images;
        foreach ($refs as $id => $filename) {
            if ($filename === null || $filename === '') {
                continue;
            }
            if (!isset($images[$filename])) {
                $missing[] = $id;
                continue;
            }
            ++$linked;
            unset($unused[$filename]);
        }
        return [
            'products' => count($refs),
            'images' => count($images),
            'linked' => $linked,
            'relinked' => $relinked,
            'missing' => count($missing),
            'missing_product_ids' => array_slice($missing, 0, 10),
            'unmatched' => count($unused),
        ];
    }

    public static function digest(string $name, string $bytes): string
    {
        $mime = @getimagesizefromstring($bytes)['mime'] ?? '';
        if (!preg_match('/^[a-zA-Z0-9_-]+\.(jpe?g|png|webp)$/iD', $name)
            || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new BadRequestException('Backup contains an invalid product image. Check the image files before continuing.');
        }
        return hash('sha256', $bytes);
    }

    public static function products(PDO $pdo): array
    {
        // Pre-image versions of the schema can still be restored.
        if (!$pdo->query("SHOW COLUMNS FROM products LIKE 'image_path'")->fetch()) {
            return $pdo->query('SELECT id, NULL AS image_path FROM products')->fetchAll(PDO::FETCH_ASSOC);
        }
        return $pdo->query('SELECT id, sku, name, image_path FROM products')->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function previousLinks(PDO $pdo, array $images): array
    {
        $links = [];
        foreach (self::products($pdo) as $row) {
            $file = $row['image_path'];
            if (!$file || !isset($images[$file])) {
                continue;
            }
            $path = ProductService::getProductImagesDirectory() . DIRECTORY_SEPARATOR . $file;
            if (is_file($path) && hash_file('sha256', $path) === $images[$file]) {
                $links[$row['id']] = $row;
            }
        }
        return $links;
    }

    public static function reconcile(PDO $pdo, array $images, array $previous): array
    {
        foreach ($images as $file => $hash) {
            $path = ProductService::getProductImagesDirectory() . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path) || hash_file('sha256', $path) !== $hash) {
                throw new BadRequestException('A restored product image failed verification.');
            }
        }
        $rows = self::products($pdo);
        $refs = array_column($rows, 'image_path', 'id');
        $used = array_fill_keys(array_filter($refs), true);
        $relinked = 0;
        foreach ($rows as $row) {
            $id = $row['id'];
            $old = $previous[$id] ?? null;
            // A filename containing an ID alone cannot prove a match across computers.
            if (!$old || !isset($row['sku'], $row['name']) || !empty($row['image_path'])
                || $row['sku'] !== $old['sku'] || $row['name'] !== $old['name']
                || isset($used[$old['image_path']])) {
                continue;
            }
            $stmt = $pdo->prepare("UPDATE products SET image_path = ?, updated_at = updated_at
                WHERE id = ? AND (image_path IS NULL OR image_path = '')");
            $stmt->execute([$old['image_path'], $id]);
            if ($stmt->rowCount() === 1) {
                $refs[$id] = $old['image_path'];
                $used[$old['image_path']] = true;
                ++$relinked;
            }
        }
        return self::report($refs, $images, $relinked);
    }
}
