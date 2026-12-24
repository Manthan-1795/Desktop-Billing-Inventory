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
     * @return list<array{id: string, filename: string, size_bytes: int, created_at: string, kind: string, status: string, image_report: ?array}>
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
            $report = null;
            try {
                $archive = $this->localArchive($file, false);
                $report = BackupImages::report(BackupImages::references(
                    $this->validateAndParseBackup($archive['sql'])
                ), $archive['images']);
            } catch (Throwable) {
                // Keep a damaged backup visible so the administrator can inspect or remove it.
            }
            $items[] = [
                'id' => $name,
                'filename' => $name,
                'size_bytes' => filesize($file) ?: 0,
                'created_at' => gmdate('c', $mtime),
                'kind' => str_starts_with($name, 'pre_restore_') ? 'pre_restore' : 'manual',
                'status' => $report === null ? 'unverified' : 'valid',
                'image_report' => $report,
            ];
        }

        usort($items, static fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
        return $items;
    }

    /**
     * @return array{id: string, filename: string, size_bytes: int, created_at: string, kind: string, status: string, image_report: array}
     */
    public function createBackup(string $prefix = 'backup'): array
    {
        $dir = $this->ensureDir();
        $safePrefix = preg_replace('/[^A-Za-z0-9_]/', '_', $prefix) ?: 'backup';
        do {
            $filename = sprintf('%s_%s_%s.sql', $safePrefix, gmdate('Ymd_His'), bin2hex(random_bytes(4)));
            $target = $dir . DIRECTORY_SEPARATOR . $filename;
        } while (file_exists($target) || file_exists($target . '.assets.zip'));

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

        $raw = $header . $sqlBody;
        $refs = BackupImages::references($this->validateAndParseBackup($raw));
        try {
            $images = $this->backupProductImages($target, $raw);
            $report = BackupImages::report($refs, $images);
            // Publish the SQL last so an incomplete ZIP never appears as a finished backup.
            if (file_put_contents($target, $raw, LOCK_EX) !== strlen($raw)) {
                throw new BadRequestException('Could not write the complete SQL backup.');
            }
        } catch (Throwable $e) {
            @unlink($target . '.assets.zip');
            @unlink($target);
            throw $e;
        }
        Logger::info('backup.created', ['filename' => $filename]);

        return [
            'id' => $filename,
            'filename' => $filename,
            'size_bytes' => filesize($target) ?: 0,
            'created_at' => gmdate('c'),
            'kind' => str_starts_with($filename, 'pre_restore_') ? 'pre_restore' : 'manual',
            'status' => 'valid',
            'image_report' => $report,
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

    private function localArchive(string $path, bool $verifyBytes = true): array
    {
        $zip = $path . '.assets.zip';
        return BackupArchive::read(is_file($zip) ? $zip : null, $this->readSql($path), $verifyBytes);
    }

    private function readSql(string $path): string
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new BadRequestException('Unable to read backup file.');
        }
        return $raw;
    }

    private function uploadedArchive(string $path, string $name, ?string $assets): array
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'zip' => BackupArchive::read($path, null),
            'sql' => BackupArchive::read($assets, $this->readSql($path)),
            default => throw new BadRequestException('Select a portable ZIP or an SQL backup.'),
        };
    }

    public function restoreBackup(string $id): array
    {
        $path = $this->resolveBackupPath($id);
        return $this->executeRestoreWithSafety($this->localArchive($path), basename($path), false);
    }

    public function inspectUploadedBackup(string $backupFilePath, string $originalName, ?string $assetsFilePath = null): array
    {
        $archive = $this->uploadedArchive($backupFilePath, $originalName, $assetsFilePath);
        $meta = $this->validateAndInspectBackupRaw($archive['sql'], true);
        $refs = BackupImages::references($meta['statements']);
        unset($meta['statements']);
        $meta['filename'] = $originalName;
        $meta['format'] = strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) === 'zip' ? 'portable_zip' : 'sql';
        $meta['assets'] = $archive['counts'];
        $meta['image_report'] = BackupImages::report($refs, $archive['images']);
        return $meta;
    }

    public function restoreUploadedBackup(string $backupFilePath, string $originalName, ?string $assetsFilePath = null): array
    {
        $archive = $this->uploadedArchive($backupFilePath, $originalName, $assetsFilePath);
        return $this->executeRestoreWithSafety($archive, $originalName, true);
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
        $archive = $this->localArchive($path);
        $raw = $archive['sql'];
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

        try {
            if (!$zip->addFromString('backup.sql', $raw)) {
                throw new BadRequestException('Unable to add SQL to the portable backup.');
            }
            $assets = $archive['path'];
            if ($assets !== null) {
                $source = new ZipArchive();
                if ($source->open($assets, ZipArchive::RDONLY) !== true) {
                    throw new BadRequestException('Could not read the companion assets archive.');
                }
                try {
                    foreach ($archive['entries'] as $key => $i) {
                        if (!$zip->addFromString('assets/' . $key, BackupArchive::bytes($source, $i))) {
                            throw new BadRequestException('Could not add a file to the portable backup.');
                        }
                    }
                } finally {
                    $source->close();
                }
            }
            $manifest = json_encode([
                'format' => 'dbi-portable-backup',
                'version' => $meta['version'],
                'created_at' => $meta['created_at'],
                'database' => $meta['database'],
                'table_count' => $meta['table_count'],
                'asset_count' => count($archive['entries']),
            ], JSON_THROW_ON_ERROR);
            if (!$zip->addFromString('assets/' . BackupArchive::INDEX, $this->imageIndex($raw, $archive['images']))
                || !$zip->addFromString('manifest.json', $manifest) || !$zip->close()) {
                throw new BadRequestException('Unable to finish the portable backup.');
            }
            $bytes = file_get_contents($tmpZip);
            if ($bytes === false) {
                throw new BadRequestException('Unable to read generated portable bundle.');
            }
        } finally {
            unset($zip);
            @unlink($tmpZip);
        }

        $bundleName = preg_replace('/\.sql$/i', '', basename($path)) . '.zip';
        return ['filename' => $bundleName, 'bytes' => $bytes];
    }

    private function executeRestoreWithSafety(array $archive, string $sourceLabel, bool $crossComputer): array
    {
        $statements = $this->validateAndParseBackup($archive['sql'], $crossComputer);
        BackupImages::references($statements);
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
            $pdo = Database::connect();
            $previous = BackupImages::previousLinks($pdo, $archive['images']);
            $preRestore = $this->createBackup('pre_restore');
            $this->executeStatements($pdo, $statements);

            $tableCount = count($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
            if ($tableCount === 0) {
                throw new BadRequestException('Database integrity verification failed after restore.');
            }
            $pdo->query('SELECT COUNT(*) FROM roles')->fetchColumn();

            $this->restoreAssets($archive);
            $report = BackupImages::reconcile($pdo, $archive['images'], $previous);

            Logger::info('backup.restore_succeeded', [
                'filename' => $sourceLabel,
                'pre_restore_backup' => $preRestore['filename'],
                'verified_tables' => $tableCount,
                'image_report' => $report,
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
                'restored_assets' => count($archive['entries']),
                'image_report' => $report,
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
                        $this->restoreAssets($this->localArchive($prePath));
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
        // A backup made before WhatsApp sharing has no DROP/CREATE for this table.
        // Never let a restored invoice inherit another customer's contact history.
        if (!preg_grep('/^\s*CREATE\s+TABLE\s+`invoice_whatsapp_shares`/i', $statements)
            && $pdo->query("SHOW TABLES LIKE 'invoice_whatsapp_shares'")->fetchColumn()) {
            $pdo->exec('DELETE FROM invoice_whatsapp_shares');
        }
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

    private function imageIndex(string $sql, array $images): string
    {
        return json_encode([
            'sql_sha256' => hash('sha256', str_replace("\r\n", "\n", $sql)),
            'images' => $images,
        ], JSON_THROW_ON_ERROR);
    }

    private function backupProductImages(string $sqlBackupPath, string $raw): array
    {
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
            return [];
        }
        if (!class_exists(ZipArchive::class)) {
            throw new BadRequestException('ZIP support is required to back up the asset files.');
        }
        $zipPath = $sqlBackupPath . '.assets.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new BadRequestException('Could not create the backup assets archive.');
        }
        $images = [];
        foreach ($entries as $entry) {
            if (str_starts_with($entry['name'], 'products/')) {
                $name = basename($entry['name']);
                $bytes = file_get_contents($entry['path']);
                if ($bytes === false) {
                    throw new BadRequestException('A product image could not be read.');
                }
                $images[$name] = BackupImages::digest($name, $bytes);
            }
            if (!$zip->addFile($entry['path'], $entry['name'])) {
                throw new BadRequestException('A backup asset could not be added.');
            }
        }
        if (!$zip->addFromString(BackupArchive::INDEX, $this->imageIndex($raw, $images)) || !$zip->close()) {
            throw new BadRequestException('Could not finish the backup assets archive.');
        }
        return BackupArchive::read($zipPath, $raw)['images'];
    }

    private function restoreAssets(array $archive): void
    {
        if (!$archive['entries']) {
            return;
        }
        $zip = new ZipArchive();
        if ($zip->open($archive['path'], ZipArchive::RDONLY) !== true) {
            throw new BadRequestException('Unable to open backup assets archive.');
        }
        $base = SettingsRepository::getAssetsDirectory();
        $logos = [];
        try {
            foreach ($archive['entries'] as $key => $i) {
                [$folder, $name] = explode('/', $key, 2);
                $dir = match ($folder) {
                    'logos' => $base,
                    'config' => SettingsRepository::getConfigDirectory(),
                    default => $base . DIRECTORY_SEPARATOR . $folder,
                };
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    throw new BadRequestException('Cannot create the backup asset folder.');
                }
                $dest = $dir . DIRECTORY_SEPARATOR . $name;
                $data = BackupArchive::bytes($zip, $i);
                if (is_link($dir) || is_link($dest) || file_put_contents($dest, $data, LOCK_EX) !== strlen($data)) {
                    throw new BadRequestException('Cannot write a restored asset.');
                }
                if ($folder === 'logos') {
                    $logos[$name] = $dest;
                }
            }
        } finally {
            $zip->close();
        }
        $this->rebindRestoredCompanyLogoPath($logos);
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
}
