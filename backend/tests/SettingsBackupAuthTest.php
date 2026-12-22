<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\AuthController;
use App\Controllers\BackupController;
use App\Controllers\SettingsController;
use App\Exceptions\BadRequestException;
use App\Exceptions\ConflictException;
use App\Exceptions\ForbiddenException;
use App\Exceptions\UnauthorizedException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Services\AuthService;
use App\Services\BackupService;

Env::load(dirname(__DIR__));

$passed = 0;
$failed = 0;

function assertSba(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_sba_' . uniqid();
$_ENV['APP_SESSION_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'sessions';
$_ENV['APP_CONFIG_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'config';
$_ENV['APP_ASSETS_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'assets';
$_ENV['APP_BACKUP_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'backups';

$authService = new AuthService();
$authCtrl = new AuthController($authService);
$settingsCtrl = new SettingsController();
$backupCtrl = new BackupController();
$backupService = new BackupService();

$pdo = Database::connect();
$initialUsersCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();

try {
    // 1. Unauthorized access blocked (401)
    $got401 = false;
    try {
        $settingsCtrl->getCompany(new Request('GET', '/api/v1/settings/company'));
    } catch (UnauthorizedException $e) {
        $got401 = $e->getStatusCode() === 401;
    }
    assertSba($got401, 'Unauthenticated request to protected settings returns 401');

    $gotBackup401 = false;
    try {
        $backupCtrl->history(new Request('GET', '/api/v1/backup/history'));
    } catch (UnauthorizedException $e) {
        $gotBackup401 = $e->getStatusCode() === 401;
    }
    assertSba($gotBackup401, 'Unauthenticated request to backup history returns 401');

    // 2. First-run admin setup & duplicate setup prevention
    if ($initialUsersCount === 0) {
        $session = $authService->setupAdmin([
            'full_name' => 'Test Admin',
            'username' => 'test_admin_sba',
            'email' => 'admin@local.test',
            'password' => 'StrongPass123!',
        ]);
        $token = $session['token'];
        assertSba(strlen($token) === 64 && $session['user']['role'] === 'admin', 'First-run admin setup creates user and issues session token');

        $dupSetup = false;
        try {
            $authService->setupAdmin([
                'full_name' => 'Second Admin',
                'username' => 'second_admin',
                'password' => 'StrongPass123!',
            ]);
        } catch (ConflictException $e) {
            $dupSetup = $e->getStatusCode() === 409;
        }
        assertSba($dupSetup, 'Duplicate administrator setup blocked with 409');

        // Login wrong & correct password
        $wrongLogin = false;
        try {
            $authService->login('test_admin_sba', 'WrongPassword');
        } catch (UnauthorizedException $e) {
            $wrongLogin = true;
        }
        assertSba($wrongLogin, 'Login with wrong password rejected with 401');

        $goodLogin = $authService->login('test_admin_sba', 'StrongPass123!');
        $token = $goodLogin['token'];
        assertSba(strlen($token) === 64, 'Login with valid credentials succeeds');
        assertSba(!isset($goodLogin['user']['password_hash']), 'Password hash is never exposed in login response');

        // Query-string token must be rejected
        $gotQueryToken401 = false;
        try {
            $settingsCtrl->getCompany(new Request('GET', '/api/v1/settings/company', ['token' => $token]));
        } catch (UnauthorizedException $e) {
            $gotQueryToken401 = true;
        }
        assertSba($gotQueryToken401, 'Query-string session token rejected (Bearer header required)');

        // Role-based access control: non-admin token rejected with 403
        $cashierSession = $authService->issueSession([
            'id' => 999,
            'full_name' => 'Cashier',
            'username' => 'cashier',
            'role' => 'cashier',
        ]);
        $got403 = false;
        try {
            $settingsCtrl->getCompany(new Request('GET', '/api/v1/settings/company', [], [], [], ['authorization' => 'Bearer ' . $cashierSession['token']]));
        } catch (ForbiddenException $e) {
            $got403 = $e->getStatusCode() === 403;
        }
        assertSba($got403, 'Non-admin role rejected with 403 ForbiddenException');

        // Session expiration & logout
        $expiredSession = $authService->issueSession(['id' => 1, 'role' => 'admin'], -10);
        assertSba($authService->validateToken($expiredSession['token']) === null, 'Expired session token is rejected');

        $authService->logout($cashierSession['token']);
        assertSba($authService->validateToken($cashierSession['token']) === null, 'Logout invalidates session token');

        $authHeaders = ['authorization' => 'Bearer ' . $token];

        // 3. Company, Invoice & Application Settings
        $origCompany = $pdo->query('SELECT * FROM company_settings LIMIT 1')->fetch();
        $origInvoice = $pdo->query('SELECT * FROM invoice_settings LIMIT 1')->fetch();

        $badGstin = false;
        try {
            $settingsCtrl->updateCompany(new Request('PUT', '/api/v1/settings/company', [], [
                'company_name' => 'Demo Co',
                'gstin' => 'BADGSTIN',
            ], [], $authHeaders));
        } catch (ValidationException $e) {
            $badGstin = isset($e->getErrors()['gstin']);
        }
        assertSba($badGstin, 'Company settings rejects invalid GSTIN with 422');

        ob_start();
        $settingsCtrl->updateCompany(new Request('PUT', '/api/v1/settings/company', [], [
            'company_name' => 'Updated Local Biz',
            'gstin' => '27AAPFU0939F1ZV',
            'state_code' => '27',
        ], [], $authHeaders));
        $compOut = json_decode(ob_get_clean(), true);
        assertSba(($compOut['data']['company_name'] ?? '') === 'Updated Local Biz', 'Company profile updated cleanly');

        ob_start();
        $settingsCtrl->updateInvoice(new Request('PUT', '/api/v1/settings/invoice', [], [
            'invoice_prefix' => 'INV-26-',
            'purchase_prefix' => 'PUR-26-',
            'sales_return_prefix' => 'SRN-26-',
            'purchase_return_prefix' => 'PRN-26-',
            'number_padding' => 5,
            'footer_note' => 'Updated footer',
        ], [], $authHeaders));
        $invOut = json_decode(ob_get_clean(), true);
        assertSba(
            ($invOut['data']['invoice_prefix'] ?? '') === 'INV-26-'
            && (int) ($invOut['data']['next_invoice_number'] ?? 0) === (int) ($origInvoice['next_invoice_number'] ?? 1),
            'Invoice prefix updated without resetting next_invoice_number counter'
        );

        ob_start();
        $settingsCtrl->updateApplication(new Request('PUT', '/api/v1/settings/application', [], [
            'currency_code' => 'INR',
            'currency_symbol' => '₹',
            'date_format' => 'YYYY-MM-DD',
            'default_page_size' => 20,
            'low_stock_alert_enabled' => true,
        ], [], $authHeaders));
        $appOut = json_decode(ob_get_clean(), true);
        assertSba((int) ($appOut['data']['default_page_size'] ?? 0) === 20, 'Application preferences persisted');

        // Restore original company & invoice settings
        if ($origCompany) {
            $pdo->prepare('UPDATE company_settings SET company_name = ?, gstin = ?, state_code = ?, updated_by = NULL WHERE id = ?')
                ->execute([$origCompany['company_name'], $origCompany['gstin'], $origCompany['state_code'], $origCompany['id']]);
        }
        if ($origInvoice) {
            $pdo->prepare('UPDATE invoice_settings SET invoice_prefix = ?, purchase_prefix = ?, sales_return_prefix = ?, purchase_return_prefix = ?, footer_note = ?, updated_by = NULL WHERE id = ?')
                ->execute([$origInvoice['invoice_prefix'], $origInvoice['purchase_prefix'], $origInvoice['sales_return_prefix'], $origInvoice['purchase_return_prefix'], $origInvoice['footer_note'], $origInvoice['id']]);
        }

        // 4. Backup & Restore tests
        $backup = $backupService->createBackup('manual');
        $history = $backupService->listBackups();
        assertSba(count($history) === 1 && $history[0]['status'] === 'valid', 'Backup created and listed in history');

        // Invalid backup rejected
        $badSqlRejected = false;
        try {
            $backupService->validateAndParseBackup("-- Invalid\nDROP DATABASE mysql;");
        } catch (BadRequestException $e) {
            $badSqlRejected = true;
        }
        assertSba($badSqlRejected, 'Malformed/dangerous backup rejected');

        // Conditional comment bypass & qualified db.table rejected even with valid checksum/HMAC
        $bodyComment = "SET FOREIGN_KEY_CHECKS = 0;\n/*!50000 CREATE DATABASE evil */;\nSET FOREIGN_KEY_CHECKS = 1;\n";
        $fakeHeader = "-- DesktopBillingInventory Backup\n-- Checksum: " . hash('sha256', $bodyComment) . "\n-- BODY_START\n";
        $commentRejected = false;
        try {
            $backupService->validateAndParseBackup($fakeHeader . $bodyComment);
        } catch (BadRequestException $e) {
            $commentRejected = true;
        }
        assertSba($commentRejected, 'MySQL conditional comment (/*!...*/) rejected by parser');

        $bodyQual = "SET FOREIGN_KEY_CHECKS = 0;\nDROP TABLE IF EXISTS `mysql`.`user`;\nSET FOREIGN_KEY_CHECKS = 1;\n";
        $qualRejected = false;
        try {
            $backupService->validateAndParseBackup("-- DesktopBillingInventory Backup\n-- Checksum: " . hash('sha256', $bodyQual) . "\n-- BODY_START\n" . $bodyQual);
        } catch (BadRequestException $e) {
            $qualRejected = true;
        }
        assertSba($qualRejected, 'Qualified db.table reference rejected by allowlist');

        $bodyTrunc = "SET FOREIGN_KEY_CHECKS = 0;\nDROP TABLE IF EXISTS `roles`;\n";
        $truncRejected = false;
        try {
            $backupService->validateAndParseBackup("-- DesktopBillingInventory Backup\n-- Checksum: " . hash('sha256', $bodyTrunc) . "\n-- BODY_START\n" . $bodyTrunc);
        } catch (BadRequestException $e) {
            $truncRejected = true;
        }
        assertSba($truncRejected, 'Truncated backup missing completion marker rejected');

        // Tampered HMAC rejected
        $rawValid = $backupService->getBackupFileBytes($backup['filename'])['bytes'];
        $tamperedHmac = preg_replace('/-- HMAC:\s*[a-f0-9]{64}/', '-- HMAC: ' . str_repeat('0', 64), $rawValid);
        $hmacRejected = false;
        try {
            $backupService->validateAndParseBackup((string) $tamperedHmac);
        } catch (BadRequestException $e) {
            $hmacRejected = true;
        }
        assertSba($hmacRejected, 'Tampered HMAC signature rejected');

        // Path traversal rejected
        $pathRejected = false;
        try {
            $backupService->deleteBackup('../evil.sql');
        } catch (BadRequestException $e) {
            $pathRejected = true;
        }
        assertSba($pathRejected, 'Path traversal in backup ID rejected');

        // Successful restore + automatic pre-restore backup
        $restoreRes = $backupService->restoreBackup($backup['filename']);
        assertSba(
            $restoreRes['verified_tables'] >= 25 && str_starts_with($restoreRes['pre_restore_backup'], 'pre_restore_'),
            'Restore succeeds with automatic pre-restore backup and integrity verification'
        );

        // Delete backup
        $backupService->deleteBackup($backup['filename']);
        $backupService->deleteBackup($restoreRes['pre_restore_backup']);
        assertSba($backupService->listBackups() === [], 'Backup deletion removes backup files');
    }
} finally {
    // Remove temporary test admin user so initial clean state is preserved
    $pdo->prepare("DELETE FROM users WHERE username = 'test_admin_sba'")->execute();

    // Cleanup temp directories
    if (is_dir($tmpRoot)) {
        $it = new RecursiveDirectoryIterator($tmpRoot, RecursiveDirectoryIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file->isDir()) {
                @rmdir($file->getRealPath());
            } else {
                @unlink($file->getRealPath());
            }
        }
        @rmdir($tmpRoot);
    }
    @rmdir($tmpRoot);
    unset($_ENV['APP_SESSION_DIR'], $_ENV['APP_CONFIG_DIR'], $_ENV['APP_ASSETS_DIR'], $_ENV['APP_BACKUP_DIR']);
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
