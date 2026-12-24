<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\BadRequestException;
use ZipArchive;

/** One reader for local, companion and portable archives. Inspection never writes files. */
final class BackupArchive
{
    public const INDEX = 'product-images.json';

    public static function read(?string $path, ?string $sql, bool $verifyBytes = true): array
    {
        $counts = ['products' => 0, 'documents' => 0, 'logos' => 0, 'config' => 0];
        $images = [];
        $entries = [];
        $index = null;
        if ($path !== null) {
            if (!class_exists(ZipArchive::class)) {
                throw new BadRequestException('ZIP support is required to open backup assets.');
            }
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new BadRequestException('Unable to open the backup archive.');
            }
            try {
                $portable = $sql === null;
                $seen = [];
                for ($i = 0; $i < $zip->numFiles; ++$i) {
                    $entry = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                    if (str_contains($entry, '..') || str_starts_with($entry, '/') || str_contains($entry, ':')) {
                        throw new BadRequestException('Backup archive contains an unsafe file path.');
                    }
                    if (str_ends_with($entry, '/')) {
                        continue;
                    }
                    if (preg_match('~^[^/]+\.sql$~iD', $entry)) {
                        if (!$portable || $sql !== null) {
                            throw new BadRequestException('Select one portable ZIP, or SQL with its matching assets archive.');
                        }
                        $sql = self::bytes($zip, $i);
                        continue;
                    }
                    $key = preg_replace('~^assets/~', '', $entry);
                    if ($key === self::INDEX) {
                        if ($index !== null) {
                            throw new BadRequestException('Duplicate image index in backup.');
                        }
                        $index = json_decode(self::bytes($zip, $i), true);
                        if (!is_array($index) || !is_array($index['images'] ?? null)) {
                            throw new BadRequestException('Invalid backup image index.');
                        }
                        continue;
                    }
                    if ($key === 'config/app_preferences.json') {
                        $folder = 'config';
                        $file = 'app_preferences.json';
                    } elseif (preg_match('~^(products|documents|logos)/([^/]+)$~D', $key, $m)) {
                        [, $folder, $file] = $m;
                    } else {
                        continue;
                    }
                    if (isset($seen[strtolower($key)]) || $file === '.' || basename($file) !== $file
                        || ($folder === 'logos' && !str_starts_with($file, 'company_logo_'))) {
                        throw new BadRequestException('Duplicate or invalid asset filename in backup.');
                    }
                    $seen[strtolower($key)] = true;
                    if ($folder === 'products') {
                        if (($zip->statIndex($i)['size'] ?? 0) > 5 * 1024 * 1024) {
                            throw new BadRequestException('A backup product image exceeds 5 MB.');
                        }
                        $images[$file] = $verifyBytes ? BackupImages::digest($file, self::bytes($zip, $i)) : '';
                    }
                    ++$counts[$folder];
                    $entries[$key] = $i;
                }
            } finally {
                $zip->close();
            }
        }
        if ($sql === null || $sql === '') {
            throw new BadRequestException('No database SQL file found. Select the portable ZIP or the SQL file first.');
        }
        if ($index !== null) {
            if (($index['sql_sha256'] ?? '') !== hash('sha256', str_replace("\r\n", "\n", $sql))) {
                throw new BadRequestException('This assets archive belongs to a different SQL backup. Select the matching pair.');
            }
            $expected = $index['images'];
            ksort($expected);
            ksort($images);
            if (array_keys($images) !== array_keys($expected) || ($verifyBytes && $images !== $expected)) {
                throw new BadRequestException('Product images are missing or changed in this archive.');
            }
        }
        return compact('path', 'sql', 'images', 'counts', 'entries');
    }

    public static function bytes(ZipArchive $zip, int $i): string
    {
        $bytes = $zip->getFromIndex($i);
        if ($bytes === false || strlen($bytes) !== ($zip->statIndex($i)['size'] ?? -1)) {
            throw new BadRequestException('Unable to read a complete backup file from the archive.');
        }
        return $bytes;
    }
}
