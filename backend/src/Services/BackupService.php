<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\BadRequestException;
use App\Exceptions\ConflictException;
use App\Exceptions\HttpException;
use App\Exceptions\NotFoundException;
use App\Helpers\Logger;
use App\Models\SettingsRepository;
use PDO;
use Throwable;
use ZipArchive;

final class BackupService
{
    private const HEADER_MARKER = '-- DesktopBillingInventory Backup';
    private const BODY_MARKER = "-- BODY_START\n";
    private const END_MARKER = 'SET FOREIGN_KEY_CHECKS = 1;';

    public static function getBackupDirectory(): string
    {
        $configured = trim(Env::get('APP_BACKUP_DIR', ''));
        if ($configured !== '') {
            return $configured;
        }
        $appData = getenv('APPDATA');
        if (is_string($appData) && $appData !== '') {
            return rtrim($appData, '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'backups';
        }
        return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'backups';
    }

    /**
     * @return list<array{id: string, filename: string, size_bytes: int, created_at: string, kind: string, status: string}>
     */
    public function listBackups(): array
    {
        $dir = self::getBackupDirectory();
        if (!is_dir($dir)) {
            return [];
        }

        $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        $items = [];
        foreach ($files as $file) {
            $name = basename($file);
            $mtime = filemtime($file) ?: time();
            $items[] = [
                'id' => $name,
                'filename' => $name,
                'size_bytes' => filesize($file) ?: 0,
                'created_at' => gmdate('c', $mtime),
                'kind' => str_starts_with($name, 'pre_restore_') ? 'pre_restore' : 'manual',
                'status' => $this->isHeaderValid($file) ? 'valid' : 'unverified',
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
        return $items;
    }

    /**
     * @return array{id: string, filename: string, size_bytes: int, created_at: string, kind: string, status: string}
     */
    public function createBackup(string $prefix = 'backup'): array
    {
        $dir = $this->ensureDir();
        $safePrefix = preg_replace('/[^A-Za-z0-9_]/', '_', $prefix) ?: 'backup';
        $filename = sprintf('%s_%s_%s.sql', $safePrefix, gmdate('Ymd_His'), bin2hex(random_bytes(2)));
        $target = $dir . DIRECTORY_SEPARATOR . $filename;

        $sqlBody = $this->dumpDatabaseBody(Database::connect());
        $checksum = hash('sha256', $sqlBody);
        $hmac = hash_hmac('sha256', $sqlBody, $this->getOrCreateHmacKey());
        $dbName = Env::get('DB_NAME', 'inventory_billing_db');

        $header = implode("\n", [
            self::HEADER_MARKER,
            '-- Version: 1.0',
            '-- Database: ' . $dbName,
            '-- Created: ' . gmdate('c'),
            '-- Checksum: ' . $checksum,
            '-- HMAC: ' . $hmac,
        ]) . "\n" . self::BODY_MARKER;

        file_put_contents($target, $header . $sqlBody, LOCK_EX);
        $this->backupProductImages($target);
        Logger::info('backup.created', ['filename' => $filename]);

        return [
            'id' => $filename,
            'filename' => $filename,
            'size_bytes' => filesize($target) ?: 0,
            'created_at' => gmdate('c'),
            'kind' => str_starts_with($filename, 'pre_restore_') ? 'pre_restore' : 'manual',
            'status' => 'valid',
        ];
    }

    public function getBackupFileBytes(string $id): array
    {
        $path = $this->resolveBackupPath($id);
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new BadRequestException('Unable to read backup file.');
        }
        return ['filename' => basename($path), 'bytes' => $bytes];
    }

    public function deleteBackup(string $id): void
    {
        $path = $this->resolveBackupPath($id);
        if (!@unlink($path)) {
            throw new BadRequestException('Unable to delete backup file.');
        }
        $assetsZip = $path . '.assets.zip';
        if (is_file($assetsZip)) {
            @unlink($assetsZip);
        }
        Logger::info('backup.deleted', ['filename' => basename($path)]);
    }

    /**
     * @return array{restored_from: string, pre_restore_backup: string, verified_tables: int}
     */
    public function restoreBackup(string $id): array
    {
        $path = $this->resolveBackupPath($id);
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new BadRequestException('Unable to read backup file.');
        }

        $statements = $this->validateAndParseBackup($raw);

        return $this->executeRestoreWithSafety($statements, basename($path), function () use ($path): void {
            $this->restoreProductImages($path);
        });
    }

    /**
     * Inspect an uploaded backup (.zip portable bundle or .sql + optional .assets.zip) without modifying DB.
     *
     * @return array<string, mixed>
     */
    public function inspectUploadedBackup(string $backupFilePath, string $originalName, ?string $assetsFilePath = null): array
    {
        $extracted = $this->extractUploadedBackupPayload($backupFilePath, $originalName, $assetsFilePath);
        try {
            $meta = $this->validateAndInspectBackupRaw($extracted['sql'], true);
            $meta['filename'] = $originalName;
            $meta['format'] = $extracted['format'];
            $meta['assets'] = $extracted['asset_counts'];
            return $meta;
        } finally {
            $this->cleanupTempDir($extracted['temp_dir']);
        }
    }

    /**
     * Restore from an uploaded backup (.zip portable bundle or .sql + optional .assets.zip).
     *
     * @return array{restored_from: string, pre_restore_backup: string, verified_tables: int, restored_assets: int}
     */
    public function restoreUploadedBackup(string $backupFilePath, string $originalName, ?string $assetsFilePath = null): array
    {
        $extracted = $this->extractUploadedBackupPayload($backupFilePath, $originalName, $assetsFilePath);
        try {
            $statements = $this->validateAndParseBackup($extracted['sql'], true);
            $restoredAssetsCount = 0;

            $result = $this->executeRestoreWithSafety($statements, $originalName, function () use ($extracted, &$restoredAssetsCount): void {
                if ($extracted['assets_zip_path'] !== null && is_file($extracted['assets_zip_path'])) {
                    $restoredAssetsCount = $this->restoreAssetsFromZip($extracted['assets_zip_path']);
                } elseif ($extracted['assets_dir'] !== null && is_dir($extracted['assets_dir'])) {
                    $restoredAssetsCount = $this->restoreAssetsFromDirectory($extracted['assets_dir']);
                }
            });

            $result['restored_assets'] = $restoredAssetsCount;
            return $result;
        } finally {
            $this->cleanupTempDir($extracted['temp_dir']);
        }
    }

    /**
     * Build a single portable .zip bundle containing backup.sql, manifest.json, and assets/.
     *
     * @return array{filename: string, bytes: string}
     */
    public function getPortableBundleBytes(string $id): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new BadRequestException('ZIP extension is required to create portable backup bundles.');
        }
        $path = $this->resolveBackupPath($id);
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new BadRequestException('Unable to read backup file.');
        }
        $meta = $this->validateAndInspectBackupRaw($raw, true);

        $tmpZip = tempnam(sys_get_temp_dir(), 'dbi_bundle_');
        if ($tmpZip === false) {
            throw new BadRequestException('Unable to allocate temporary bundle file.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpZip);
            throw new BadRequestException('Unable to create portable backup archive.');
        }

        $zip->addFromString('backup.sql', $raw);
        $assetCount = 0;
        $assetsZipPath = $path . '.assets.zip';
        if (is_file($assetsZipPath)) {
            $aZip = new ZipArchive();
            if ($aZip->open($assetsZipPath) === true) {
                for ($i = 0; $i < $aZip->numFiles; $i++) {
                    $entryName = $aZip->getNameIndex($i);
                    if (!is_string($entryName) || str_contains($entryName, '..')) {
                        continue;
                    }
                    $stream = $aZip->getStream($entryName);
                    if ($stream !== false) {
                        $content = stream_get_contents($stream);
                        fclose($stream);
                        if ($content !== false) {
                            $zip->addFromString('assets/' . ltrim($entryName, '/'), $content);
                            $assetCount++;
                        }
                    }
                }
                $aZip->close();
            }
        }

        $manifest = json_encode([
            'format' => 'dbi-portable-backup',
            'version' => $meta['version'],
            'created_at' => $meta['created_at'],
            'database' => $meta['database'],
            'table_count' => $meta['table_count'],
            'asset_count' => $assetCount,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $zip->addFromString('manifest.json', $manifest ?: '{}');
        $zip->close();

        $bytes = file_get_contents($tmpZip);
        @unlink($tmpZip);
        if ($bytes === false) {
            throw new BadRequestException('Unable to read generated portable bundle.');
        }

        $bundleName = preg_replace('/\.sql$/i', '', basename($path)) . '.zip';
        return ['filename' => $bundleName, 'bytes' => $bytes];
    }

    /**
     * @return array{restored_from: string, pre_restore_backup: string, verified_tables: int}
     */
    private function executeRestoreWithSafety(array $statements, string $sourceLabel, callable $restoreAssetsCallback): array
    {
        $dir = $this->ensureDir();
        $lockFp = fopen($dir . DIRECTORY_SEPARATOR . 'restore.lock', 'c+');
        if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
            if ($lockFp !== false) {
                fclose($lockFp);
            }
            throw new ConflictException('Another backup or restore operation is currently in progress.');
        }

        $preRestore = null;
        try {
            Logger::info('backup.restore_started', ['filename' => $sourceLabel]);
            $preRestore = $this->createBackup('pre_restore');
            $pdo = Database::connect();
            $this->executeStatements($pdo, $statements);

            $tableCount = count($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
            if ($tableCount === 0) {
                throw new BadRequestException('Database integrity verification failed after restore.');
            }
            $pdo->query('SELECT COUNT(*) FROM roles')->fetchColumn();

            $restoreAssetsCallback();

            Logger::info('backup.restore_succeeded', [
                'filename' => $sourceLabel,
                'pre_restore_backup' => $preRestore['filename'],
                'verified_tables' => $tableCount,
            ]);
            AuditService::log(
                'backup.restored',
                'backup',
                null,
                "Database & assets restored from {$sourceLabel} ({$tableCount} tables)",
                null,
                ['restored_from' => $sourceLabel, 'pre_restore_backup' => $preRestore['filename']]
            );

            return [
                'restored_from' => $sourceLabel,
                'pre_restore_backup' => $preRestore['filename'],
                'verified_tables' => $tableCount,
            ];
        } catch (Throwable $e) {
            Logger::error('backup.restore_failed', [
                'filename' => $sourceLabel,
                'error' => $e->getMessage(),
            ]);

            if ($preRestore !== null) {
                try {
                    $prePath = $this->resolveBackupPath($preRestore['filename']);
                    $preRaw = file_get_contents($prePath);
                    if ($preRaw !== false) {
                        $preStmts = $this->validateAndParseBackup($preRaw);
                        $this->executeStatements(Database::connect(), $preStmts);
                        $this->restoreProductImages($prePath);
                        Logger::info('backup.auto_recovery_succeeded', ['pre_restore_backup' => $preRestore['filename']]);
                    }
                } catch (Throwable $recoveryErr) {
                    Logger::error('backup.auto_recovery_failed', [
                        'pre_restore_backup' => $preRestore['filename'],
                        'error' => $recoveryErr->getMessage(),
                    ]);
                    throw new HttpException(
                        sprintf(
                            'Restore failed AND automatic recovery failed. Manual recovery required from pre-restore backup: %s',
                            $preRestore['filename']
                        ),
                        500
                    );
                }
            }

            throw $e instanceof HttpException
                ? $e
                : new BadRequestException('Restore failed and database was recovered from pre-restore backup: ' . $e->getMessage());
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    /**
     * Validate header, SHA-256 checksum, HMAC-SHA256, completeness, and strict statement allowlist.
     *
     * @return list<string>
     */
    public function validateAndParseBackup(string $raw, bool $allowCrossComputer = false): array
    {
        $info = $this->validateAndInspectBackupRaw($raw, $allowCrossComputer);
        return $info['statements'];
    }

    /**
     * @return array{version: string, database: string, created_at: string, checksum: string, authenticity: string, table_count: int, statement_count: int, statements: list<string>}
     */
    private function validateAndInspectBackupRaw(string $raw, bool $allowCrossComputer = false): array
    {
        $normalized = str_replace("\r\n", "\n", $raw);
        $markerPos = strpos($normalized, self::BODY_MARKER);
        if ($markerPos === false || !str_contains($normalized, self::HEADER_MARKER)) {
            throw new BadRequestException('Invalid backup file: missing DesktopBillingInventory header.');
        }

        $header = substr($normalized, 0, $markerPos);
        $body = substr($normalized, $markerPos + strlen(self::BODY_MARKER));

        $version = '1.0';
        if (preg_match('/^-- Version:\s*(.+)$/m', $header, $vm) === 1) {
            $version = trim($vm[1]);
        }
        if ($version !== '1.0') {
            throw new BadRequestException("Incompatible backup version ({$version}). Expected version 1.0.");
        }

        $database = 'inventory_billing_db';
        if (preg_match('/^-- Database:\s*(.+)$/m', $header, $dm) === 1) {
            $database = trim($dm[1]);
        }
        $createdAt = '';
        if (preg_match('/^-- Created:\s*(.+)$/m', $header, $cm) === 1) {
            $createdAt = trim($cm[1]);
        }

        if (preg_match('/^-- Checksum:\s*([a-f0-9]{64})$/m', $header, $m) !== 1) {
            throw new BadRequestException('Invalid backup file: missing checksum.');
        }
        if (!hash_equals($m[1], hash('sha256', $body))) {
            throw new BadRequestException('Backup integrity check failed: checksum mismatch.');
        }

        $authenticity = 'checksum_only';
        if (preg_match('/^-- HMAC:\s*([a-f0-9]{64})$/m', $header, $hm) === 1) {
            $expectedHmac = hash_hmac('sha256', $body, $this->getOrCreateHmacKey());
            if (hash_equals($hm[1], $expectedHmac)) {
                $authenticity = 'same_machine';
            } elseif ($allowCrossComputer) {
                $authenticity = 'cross_computer';
            } else {
                throw new BadRequestException('Backup authenticity check failed: HMAC mismatch.');
            }
        }

        if (!str_ends_with(trim($body), self::END_MARKER)) {
            throw new BadRequestException('Invalid or truncated backup file: missing completion marker.');
        }

        $statements = $this->splitSqlStatements($body);
        if ($statements === []) {
            throw new BadRequestException('Backup file contains no SQL statements.');
        }

        $tables = [];
        foreach ($statements as $stmt) {
            $this->assertAllowedStatement($stmt);
            if (preg_match('/^CREATE\s+TABLE\s+`([a-zA-Z0-9_]+)`/i', trim($stmt), $tm) === 1) {
                $tables[$tm[1]] = true;
            }
        }

        if ($tables === [] || !isset($tables['roles']) || !isset($tables['products'])) {
            throw new BadRequestException('Backup is incomplete: missing required application tables.');
        }

        return [
            'version' => $version,
            'database' => $database,
            'created_at' => $createdAt,
            'checksum' => $m[1],
            'authenticity' => $authenticity,
            'table_count' => count($tables),
            'statement_count' => count($statements),
            'statements' => $statements,
        ];
    }

    /**
     * Strict statement allowlist: rejects comments, conditional comments, qualified db.table names,
     * and any DDL/DCL outside the 4 safe table-restore statement shapes.
     */
    private function assertAllowedStatement(string $rawStmt): void
    {
        $stmt = trim($rawStmt);
        if ($stmt === '') {
            return;
        }

        // Reject MySQL executable/conditional comments or unquoted block comments anywhere
        if ($this->containsUnquotedComments($stmt)) {
            throw new BadRequestException('Backup contains disallowed SQL comments.');
        }

        $upper = strtoupper($stmt);

        if ($upper === 'SET FOREIGN_KEY_CHECKS = 0' || $upper === 'SET FOREIGN_KEY_CHECKS = 1') {
            return;
        }

        if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`[a-zA-Z0-9_]+`$/i', $stmt) === 1) {
            return;
        }

        if (preg_match('/^CREATE\s+TABLE\s+`[a-zA-Z0-9_]+`\s*\(/i', $stmt) === 1) {
            if (preg_match('/\b(DEFINER|DATA\s+DIRECTORY|INDEX\s+DIRECTORY|INTO\s+OUTFILE|LOAD_FILE)\b/i', $stmt) === 1) {
                throw new BadRequestException('Backup CREATE TABLE contains disallowed clauses.');
            }
            return;
        }

        if (preg_match('/^INSERT\s+INTO\s+`[a-zA-Z0-9_]+`\s*\([^)]+\)\s*VALUES\s*\(/i', $stmt) === 1) {
            return;
        }

        throw new BadRequestException('Backup contains disallowed or unrecognized SQL statement.');
    }

    private function containsUnquotedComments(string $sql): bool
    {
        $inString = false;
        $len = strlen($sql);
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($ch === '\\' && $inString && $i + 1 < $len) {
                $i++;
                continue;
            }
            if ($ch === "'") {
                if ($inString && $i + 1 < $len && $sql[$i + 1] === "'") {
                    $i++;
                    continue;
                }
                $inString = !$inString;
                continue;
            }
            if (!$inString) {
                if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                    return true;
                }
                if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                    return true;
                }
                if ($ch === '#') {
                    return true;
                }
            }
        }
        return false;
    }

    private function getOrCreateHmacKey(): string
    {
        $envKey = trim(Env::get('APP_BACKUP_KEY', ''));
        if ($envKey !== '') {
            return $envKey;
        }

        $configDir = SettingsRepository::getConfigDirectory();
        if (!is_dir($configDir)) {
            @mkdir($configDir, 0775, true);
        }
        $keyFile = $configDir . DIRECTORY_SEPARATOR . 'backup.key';
        if (is_file($keyFile)) {
            $existing = trim((string) @file_get_contents($keyFile));
            if ($existing !== '') {
                return $existing;
            }
        }

        $newKey = bin2hex(random_bytes(32));
        @file_put_contents($keyFile, $newKey, LOCK_EX);
        return $newKey;
    }

    private function isHeaderValid(string $filePath): bool
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            return false;
        }
        try {
            $this->validateAndParseBackup($raw);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function dumpDatabaseBody(PDO $pdo): string
    {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $out = ["SET FOREIGN_KEY_CHECKS = 0;\n"];

        foreach ($tables as $table) {
            $safeTable = '`' . str_replace('`', '``', (string) $table) . '`';
            $createRow = $pdo->query("SHOW CREATE TABLE {$safeTable}")->fetch(PDO::FETCH_NUM);
            if (!isset($createRow[1])) {
                continue;
            }
            $out[] = "DROP TABLE IF EXISTS {$safeTable};";
            $out[] = $createRow[1] . ";\n";

            $stmt = $pdo->query("SELECT * FROM {$safeTable}");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                continue;
            }

            $cols = array_map(static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`', array_keys($rows[0]));
            $colList = implode(', ', $cols);

            foreach (array_chunk($rows, 100) as $chunk) {
                $valueGroups = [];
                foreach ($chunk as $row) {
                    $vals = [];
                    foreach ($row as $val) {
                        if ($val === null) {
                            $vals[] = 'NULL';
                        } elseif (is_int($val) || is_float($val)) {
                            $vals[] = (string) $val;
                        } else {
                            $vals[] = $pdo->quote((string) $val);
                        }
                    }
                    $valueGroups[] = '(' . implode(', ', $vals) . ')';
                }
                $out[] = "INSERT INTO {$safeTable} ({$colList}) VALUES\n" . implode(",\n", $valueGroups) . ";\n";
            }
        }

        $out[] = self::END_MARKER . "\n";
        return implode("\n", $out);
    }

    /**
     * @param list<string> $statements
     */
    private function executeStatements(PDO $pdo, array $statements): void
    {
        foreach ($statements as $sql) {
            $trimmed = trim($sql);
            if ($trimmed !== '') {
                $pdo->exec($trimmed);
            }
        }
    }

    /**
     * Split SQL statements safely respecting single-quoted string literals.
     *
     * @return list<string>
     */
    private function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $inString = false;
        $len = strlen($sql);

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($ch === '\\' && $inString && $i + 1 < $len) {
                $current .= $ch . $sql[$i + 1];
                $i++;
                continue;
            }
            if ($ch === "'") {
                if ($inString && $i + 1 < $len && $sql[$i + 1] === "'") {
                    $current .= "''";
                    $i++;
                    continue;
                }
                $inString = !$inString;
            }
            if ($ch === ';' && !$inString) {
                if (trim($current) !== '') {
                    $statements[] = trim($current);
                }
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        if (trim($current) !== '') {
            $statements[] = trim($current);
        }
        return $statements;
    }

    private function ensureDir(): string
    {
        $dir = self::getBackupDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BadRequestException('Unable to create backup directory.');
        }
        $real = realpath($dir);
        if ($real === false) {
            throw new BadRequestException('Invalid backup directory.');
        }
        return $real;
    }

    private function resolveBackupPath(string $id): string
    {
        if (preg_match('/^[A-Za-z0-9_\-\.]+\.sql$/', $id) !== 1 || str_contains($id, '..')) {
            throw new BadRequestException('Invalid backup identifier.');
        }
        $dir = $this->ensureDir();
        $candidate = realpath($dir . DIRECTORY_SEPARATOR . $id);
        if ($candidate === false || !is_file($candidate) || !str_starts_with($candidate, $dir . DIRECTORY_SEPARATOR)) {
            throw new NotFoundException('Backup file not found.');
        }
        return $candidate;
    }

    private function backupProductImages(string $sqlBackupPath): void
    {
        if (!class_exists(ZipArchive::class)) {
            return;
        }
        $assetsBase = SettingsRepository::getAssetsDirectory();
        $assetFolders = [
            'products' => $assetsBase . DIRECTORY_SEPARATOR . 'products',
            'documents' => $assetsBase . DIRECTORY_SEPARATOR . 'documents',
        ];

        $entries = [];
        foreach ($assetFolders as $prefix => $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $files = glob($dir . DIRECTORY_SEPARATOR . '*') ?: [];
            foreach ($files as $file) {
                if (is_file($file)) {
                    $entries[] = ['path' => $file, 'name' => $prefix . '/' . basename($file)];
                }
            }
        }

        if (is_dir($assetsBase)) {
            $logoFiles = glob($assetsBase . DIRECTORY_SEPARATOR . 'company_logo_*.*') ?: [];
            foreach ($logoFiles as $lf) {
                if (is_file($lf)) {
                    $entries[] = ['path' => $lf, 'name' => 'logos/' . basename($lf)];
                }
            }
        }

        $appPrefsFile = SettingsRepository::getConfigDirectory() . DIRECTORY_SEPARATOR . 'app_preferences.json';
        if (is_file($appPrefsFile)) {
            $entries[] = ['path' => $appPrefsFile, 'name' => 'config/app_preferences.json'];
        }

        if ($entries === []) {
            return;
        }

        $zipPath = $sqlBackupPath . '.assets.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return;
        }
        foreach ($entries as $entry) {
            $zip->addFile($entry['path'], $entry['name']);
        }
        $zip->close();
    }

    private function restoreProductImages(string $sqlBackupPath): void
    {
        $zipPath = $sqlBackupPath . '.assets.zip';
        if (!is_file($zipPath) || !class_exists(ZipArchive::class)) {
            return;
        }
        $this->restoreAssetsFromZip($zipPath);
    }

    private function restoreAssetsFromZip(string $zipPath): int
    {
        if (!is_file($zipPath) || !class_exists(ZipArchive::class)) {
            return 0;
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new BadRequestException('Unable to open backup assets archive.');
        }

        $assetsBase = SettingsRepository::getAssetsDirectory();
        $targetDirs = [];
        foreach (['products', 'documents'] as $folder) {
            $dir = $assetsBase . DIRECTORY_SEPARATOR . $folder;
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                continue;
            }
            $real = realpath($dir);
            if ($real !== false) {
                $targetDirs[$folder] = $real;
            }
        }
        $realBase = realpath($assetsBase);
        if ($realBase !== false) {
            $targetDirs['logos'] = $realBase;
        }
        $configDir = SettingsRepository::getConfigDirectory();
        if (!is_dir($configDir)) {
            @mkdir($configDir, 0775, true);
        }
        $realConfigDir = realpath($configDir);
        if ($realConfigDir !== false) {
            $targetDirs['config'] = $realConfigDir;
        }

        $restoredCount = 0;
        $restoredLogos = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if (!is_string($entryName) || str_contains($entryName, '..')) {
                continue;
            }
            $normalizedEntry = ltrim(str_replace('\\', '/', $entryName), '/');
            $normalizedEntry = preg_replace('/^assets\//', '', $normalizedEntry);
            if (!is_string($normalizedEntry)) {
                continue;
            }

            $folder = null;
            if (str_starts_with($normalizedEntry, 'products/')) {
                $folder = 'products';
            } elseif (str_starts_with($normalizedEntry, 'documents/')) {
                $folder = 'documents';
            } elseif (str_starts_with($normalizedEntry, 'logos/')) {
                $folder = 'logos';
            } elseif ($normalizedEntry === 'config/app_preferences.json') {
                $folder = 'config';
            }
            if ($folder === null || !isset($targetDirs[$folder])) {
                continue;
            }

            $base = basename($normalizedEntry);
            if ($base === '' || $base === '.' || $base === '..' || str_ends_with($normalizedEntry, '/')) {
                continue;
            }

            $stream = $zip->getStream($entryName);
            if ($stream === false) {
                continue;
            }
            $contents = stream_get_contents($stream);
            fclose($stream);
            if ($contents !== false) {
                $destPath = $targetDirs[$folder] . DIRECTORY_SEPARATOR . $base;
                file_put_contents($destPath, $contents, LOCK_EX);
                $restoredCount++;
                if ($folder === 'logos') {
                    $restoredLogos[$base] = $destPath;
                }
            }
        }
        $zip->close();

        $this->rebindRestoredCompanyLogoPath($restoredLogos);
        return $restoredCount;
    }

    private function restoreAssetsFromDirectory(string $assetsDir): int
    {
        $assetsBase = SettingsRepository::getAssetsDirectory();
        $restoredCount = 0;
        $restoredLogos = [];

        foreach (['products', 'documents'] as $folder) {
            $srcDir = $assetsDir . DIRECTORY_SEPARATOR . $folder;
            $dstDir = $assetsBase . DIRECTORY_SEPARATOR . $folder;
            if (!is_dir($srcDir)) {
                continue;
            }
            if (!is_dir($dstDir)) {
                @mkdir($dstDir, 0775, true);
            }
            $realDst = realpath($dstDir);
            if ($realDst === false) {
                continue;
            }
            foreach (glob($srcDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file)) {
                    @copy($file, $realDst . DIRECTORY_SEPARATOR . basename($file));
                    $restoredCount++;
                }
            }
        }

        $srcLogos = $assetsDir . DIRECTORY_SEPARATOR . 'logos';
        $realBase = realpath($assetsBase);
        if (is_dir($srcLogos) && $realBase !== false) {
            foreach (glob($srcLogos . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file)) {
                    $base = basename($file);
                    $dest = $realBase . DIRECTORY_SEPARATOR . $base;
                    @copy($file, $dest);
                    $restoredLogos[$base] = $dest;
                    $restoredCount++;
                }
            }
        }

        $srcConfig = $assetsDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app_preferences.json';
        if (is_file($srcConfig)) {
            $configDir = SettingsRepository::getConfigDirectory();
            if (!is_dir($configDir)) {
                @mkdir($configDir, 0775, true);
            }
            $realConfigDir = realpath($configDir);
            if ($realConfigDir !== false && @copy($srcConfig, $realConfigDir . DIRECTORY_SEPARATOR . 'app_preferences.json')) {
                $restoredCount++;
            }
        }

        $this->rebindRestoredCompanyLogoPath($restoredLogos);
        return $restoredCount;
    }

    /**
     * Re-bind company_settings.logo_path to the current machine's AppData path after cross-computer restore.
     *
     * @param array<string, string> $restoredLogos
     */
    private function rebindRestoredCompanyLogoPath(array $restoredLogos): void
    {
        if ($restoredLogos === []) {
            return;
        }
        try {
            $pdo = Database::connect();
            $row = $pdo->query('SELECT id, logo_path FROM company_settings LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if (!$row || empty($row['logo_path'])) {
                return;
            }
            $base = basename(str_replace('\\', '/', (string) $row['logo_path']));
            if (isset($restoredLogos[$base])) {
                $stmt = $pdo->prepare('UPDATE company_settings SET logo_path = :p WHERE id = :id');
                $stmt->execute(['p' => $restoredLogos[$base], 'id' => (int) $row['id']]);
            }
        } catch (Throwable $e) {
            // Non-fatal if company_settings row does not exist
        }
    }

    /**
     * @return array{format: string, sql: string, assets_zip_path: ?string, assets_dir: ?string, asset_counts: array{products: int, documents: int, logos: int}, temp_dir: ?string}
     */
    private function extractUploadedBackupPayload(string $backupFilePath, string $originalName, ?string $assetsFilePath): array
    {
        if (!is_file($backupFilePath)) {
            throw new BadRequestException('Uploaded backup file is missing.');
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $assetCounts = ['products' => 0, 'documents' => 0, 'logos' => 0, 'config' => 0];

        if ($ext === 'zip') {
            if (!class_exists(ZipArchive::class)) {
                throw new BadRequestException('ZIP support is not available on this system.');
            }
            $zip = new ZipArchive();
            if ($zip->open($backupFilePath) !== true) {
                throw new BadRequestException('Invalid or corrupted ZIP backup archive.');
            }

            $tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_restore_' . bin2hex(random_bytes(6));
            if (!@mkdir($tempDir, 0775, true) && !is_dir($tempDir)) {
                $zip->close();
                throw new BadRequestException('Unable to create temporary extraction directory.');
            }

            $sqlContent = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (!is_string($entryName) || str_contains($entryName, '..') || str_starts_with($entryName, '/') || preg_match('/^[A-Za-z]:/', $entryName) === 1) {
                    $zip->close();
                    $this->cleanupTempDir($tempDir);
                    throw new BadRequestException('Backup archive contains unsafe file path.');
                }

                $norm = ltrim(str_replace('\\', '/', $entryName), '/');
                if (str_ends_with($norm, '/')) {
                    continue;
                }

                if ($sqlContent === null && (strtolower($norm) === 'backup.sql' || (!str_contains($norm, '/') && str_ends_with(strtolower($norm), '.sql')))) {
                    $s = $zip->getStream($entryName);
                    if ($s !== false) {
                        $sqlContent = stream_get_contents($s) ?: null;
                        fclose($s);
                    }
                    continue;
                }

                $sub = preg_replace('/^assets\//', '', $norm);
                $folder = null;
                if (is_string($sub) && str_starts_with($sub, 'products/')) {
                    $folder = 'products';
                } elseif (is_string($sub) && str_starts_with($sub, 'documents/')) {
                    $folder = 'documents';
                } elseif (is_string($sub) && str_starts_with($sub, 'logos/')) {
                    $folder = 'logos';
                } elseif ($sub === 'config/app_preferences.json') {
                    $folder = 'config';
                }
                if ($folder !== null) {
                    $base = basename($sub);
                    if ($base !== '' && $base !== '.' && $base !== '..') {
                        $destDir = $tempDir . DIRECTORY_SEPARATOR . $folder;
                        if (!is_dir($destDir)) {
                            @mkdir($destDir, 0775, true);
                        }
                        $s = $zip->getStream($entryName);
                        if ($s !== false) {
                            $data = stream_get_contents($s);
                            fclose($s);
                            if ($data !== false) {
                                file_put_contents($destDir . DIRECTORY_SEPARATOR . $base, $data, LOCK_EX);
                                $assetCounts[$folder]++;
                            }
                        }
                    }
                }
            }
            $zip->close();

            if ($sqlContent === null) {
                $this->cleanupTempDir($tempDir);
                throw new BadRequestException('Portable ZIP archive does not contain a backup .sql file.');
            }

            return [
                'format' => 'portable_zip',
                'sql' => $sqlContent,
                'assets_zip_path' => null,
                'assets_dir' => $tempDir,
                'asset_counts' => $assetCounts,
                'temp_dir' => $tempDir,
            ];
        }

        if ($ext !== 'sql') {
            throw new BadRequestException('Unsupported backup file type. Please select a .zip portable backup or .sql backup file.');
        }

        $sqlContent = file_get_contents($backupFilePath);
        if ($sqlContent === false) {
            throw new BadRequestException('Unable to read uploaded .sql backup file.');
        }

        if ($assetsFilePath !== null && is_file($assetsFilePath) && class_exists(ZipArchive::class)) {
            $aZip = new ZipArchive();
            if ($aZip->open($assetsFilePath) !== true) {
                throw new BadRequestException('Invalid or corrupted companion assets ZIP archive.');
            }
            for ($i = 0; $i < $aZip->numFiles; $i++) {
                $entryName = $aZip->getNameIndex($i);
                if (!is_string($entryName) || str_contains($entryName, '..')) {
                    $aZip->close();
                    throw new BadRequestException('Assets archive contains unsafe file path.');
                }
                $norm = ltrim(str_replace('\\', '/', $entryName), '/');
                if (str_starts_with($norm, 'products/') && !str_ends_with($norm, '/')) {
                    $assetCounts['products']++;
                } elseif (str_starts_with($norm, 'documents/') && !str_ends_with($norm, '/')) {
                    $assetCounts['documents']++;
                } elseif (str_starts_with($norm, 'logos/') && !str_ends_with($norm, '/')) {
                    $assetCounts['logos']++;
                }
            }
            $aZip->close();
        }

        return [
            'format' => 'sql',
            'sql' => $sqlContent,
            'assets_zip_path' => $assetsFilePath,
            'assets_dir' => null,
            'asset_counts' => $assetCounts,
            'temp_dir' => null,
        ];
    }

    private function cleanupTempDir(?string $dir): void
    {
        if ($dir === null || !is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($dir);
    }
}
