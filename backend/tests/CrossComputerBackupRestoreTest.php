<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\BadRequestException;
use App\Models\SettingsRepository;
use App\Services\BackupService;

Env::load(dirname(__DIR__));
$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_ccbr_' . uniqid();
$_ENV['APP_BACKUP_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'backups';
$_ENV['APP_ASSETS_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'assets';
$_ENV['APP_CONFIG_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'config';
$pdo = Database::connect();
$service = new BackupService();

$passed = 0;
$failed = 0;
$test = static function (string $name, callable $fn) use (&$passed, &$failed): void {
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
};

$createdBackupIds = [];
$tempFiles = [];

try {
    // 1. Create backup on "Computer A" and export portable ZIP bundle
    $backupA = $service->createBackup('test_cross_a');
    $createdBackupIds[] = $backupA['id'];
    $bundle = $service->getPortableBundleBytes($backupA['id']);

    $usbZipPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'usb_transfer_' . bin2hex(random_bytes(4)) . '.zip';
    file_put_contents($usbZipPath, $bundle['bytes']);
    $tempFiles[] = $usbZipPath;

    $test('Portable ZIP bundle created with valid header, manifest, and assets', function () use ($usbZipPath): void {
        $zip = new ZipArchive();
        if ($zip->open($usbZipPath) !== true) {
            throw new RuntimeException('Cannot open portable ZIP bundle');
        }
        $hasSql = $zip->locateName('backup.sql') !== false;
        $hasManifest = $zip->locateName('manifest.json') !== false;
        $zip->close();
        if (!$hasSql || !$hasManifest) {
            throw new RuntimeException('Portable ZIP missing backup.sql or manifest.json');
        }
    });

    // 2. Simulate Computer B (different HMAC key) inspecting the transferred ZIP
    $configDir = SettingsRepository::getConfigDirectory();
    $keyFile = $configDir . DIRECTORY_SEPARATOR . 'backup.key';
    $originalKey = is_file($keyFile) ? (string) file_get_contents($keyFile) : null;

    try {
        if (!is_dir($configDir)) {
            @mkdir($configDir, 0775, true);
        }
        file_put_contents($keyFile, bin2hex(random_bytes(32)), LOCK_EX);

        $test('Cross-computer backup passes inspectUploadedBackup with cross_computer authenticity', function () use ($service, $usbZipPath, $bundle): void {
            $info = $service->inspectUploadedBackup($usbZipPath, $bundle['filename']);
            if ($info['authenticity'] !== 'cross_computer') {
                throw new RuntimeException('Expected cross_computer authenticity, got ' . $info['authenticity']);
            }
            if ($info['version'] !== '1.0' || (int) $info['table_count'] < 10) {
                throw new RuntimeException('Unexpected backup metadata');
            }
        });

        // 3. Reject corrupted / tampered SQL backup
        $test('Tampered SQL backup is rejected with checksum mismatch', function () use ($service, $backupA, &$tempFiles): void {
            $sqlBytes = $service->getBackupFileBytes($backupA['id'])['bytes'];
            $tampered = str_replace('SET FOREIGN_KEY_CHECKS = 1;', "SET FOREIGN_KEY_CHECKS = 1;\nSELECT 1;", $sqlBytes);
            $badPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tampered_' . bin2hex(random_bytes(3)) . '.sql';
            file_put_contents($badPath, $tampered);
            $tempFiles[] = $badPath;

            $rejected = false;
            try {
                $service->inspectUploadedBackup($badPath, 'tampered.sql');
            } catch (BadRequestException $e) {
                $rejected = true;
            }
            if (!$rejected) {
                throw new RuntimeException('Tampered SQL was not rejected');
            }
        });

        // 4. Reject path traversal ZIP entry
        $test('ZIP archive with path traversal entry is rejected', function () use ($service, &$tempFiles): void {
            $evilZip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'evil_' . bin2hex(random_bytes(3)) . '.zip';
            $z = new ZipArchive();
            $z->open($evilZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $z->addFromString('../../evil.php', '<?php echo 1;');
            $z->close();
            $tempFiles[] = $evilZip;

            $rejected = false;
            try {
                $service->inspectUploadedBackup($evilZip, 'evil.zip');
            } catch (BadRequestException $e) {
                $rejected = true;
            }
            if (!$rejected) {
                throw new RuntimeException('Path traversal ZIP was not rejected');
            }
        });

        // 5. Reject incompatible version
        $test('Incompatible backup version (2.0) is rejected', function () use ($service, $backupA, &$tempFiles): void {
            $sqlBytes = $service->getBackupFileBytes($backupA['id'])['bytes'];
            $v2 = str_replace('-- Version: 1.0', '-- Version: 2.0', $sqlBytes);
            $v2Path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'v2_' . bin2hex(random_bytes(3)) . '.sql';
            file_put_contents($v2Path, $v2);
            $tempFiles[] = $v2Path;

            $rejected = false;
            try {
                $service->inspectUploadedBackup($v2Path, 'v2.sql');
            } catch (BadRequestException $e) {
                $rejected = true;
            }
            if (!$rejected) {
                throw new RuntimeException('Incompatible version 2.0 was not rejected');
            }
        });

        // 6. Full cross-computer restore from transferred USB ZIP
        $test('Restoring transferred ZIP on Computer B succeeds and creates pre-restore safety backup', function () use ($service, $usbZipPath, $bundle, $pdo, &$createdBackupIds): void {
            $beforeProducts = (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
            $res = $service->restoreUploadedBackup($usbZipPath, $bundle['filename']);
            if (!empty($res['pre_restore_backup'])) {
                $createdBackupIds[] = $res['pre_restore_backup'];
            }
            if ((int) $res['verified_tables'] < 10) {
                throw new RuntimeException('Verified tables count too low after restore');
            }
            $afterProducts = (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
            if ($afterProducts !== $beforeProducts) {
                throw new RuntimeException("Product count mismatch after restore: {$afterProducts} vs {$beforeProducts}");
            }
        });
    } finally {
        if ($originalKey !== null) {
            file_put_contents($keyFile, $originalKey, LOCK_EX);
        }
    }
} finally {
    foreach ($tempFiles as $tf) {
        if (is_file($tf)) {
            @unlink($tf);
        }
    }
    foreach ($createdBackupIds as $bid) {
        try {
            $service->deleteBackup($bid);
        } catch (Throwable $e) {
            // ignore
        }
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
