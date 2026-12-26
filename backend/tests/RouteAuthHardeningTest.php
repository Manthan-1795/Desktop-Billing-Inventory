<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\ForbiddenException;
use App\Exceptions\UnauthorizedException;
use App\Http\Request;
use App\Routes\Router;
use App\Services\AuthService;

Env::load(dirname(__DIR__));
$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_rah_' . uniqid();
$_ENV['APP_SESSION_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'sessions';
$_ENV['APP_CONFIG_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'config';
$_ENV['APP_ASSETS_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'assets';
$_ENV['APP_BACKUP_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'backups';

$passed = 0;
$failed = 0;

function testCase(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

$router = new Router();
$registerRoutes = require __DIR__ . '/../src/Routes/api.php';
$registerRoutes($router);

$pdo = Database::connect();
$createdUserIds = [];
$createdSessionTokens = [];

try {
    // 1. Public health and auth status routes succeed without token
    testCase('Public health and auth status routes work without Bearer token', function () use ($router): void {
        foreach (['/api/health', '/api/health/database', '/api/v1/health', '/api/v1/health/database', '/api/v1/auth/status'] as $path) {
            ob_start();
            $router->dispatch(new Request('GET', $path));
            $out = ob_get_clean();
            $json = json_decode((string) $out, true);
            if (!is_array($json) || ($json['success'] ?? false) !== true) {
                throw new RuntimeException("Expected success on public route {$path}");
            }
        }
    });

    // 2. Every protected business, logout, settings, and backup route rejects unauthenticated requests with 401
    $protectedRoutes = [
        ['POST', '/api/v1/auth/logout'],
        ['GET', '/api/v1/dashboard'],
        ['GET', '/api/v1/categories'],
        ['POST', '/api/v1/categories'],
        ['GET', '/api/v1/categories/1'],
        ['PUT', '/api/v1/categories/1'],
        ['DELETE', '/api/v1/categories/1'],
        ['GET', '/api/v1/units'],
        ['POST', '/api/v1/units'],
        ['PUT', '/api/v1/units/1'],
        ['DELETE', '/api/v1/units/1'],
        ['GET', '/api/v1/products'],
        ['POST', '/api/v1/products'],
        ['GET', '/api/v1/products/1'],
        ['PUT', '/api/v1/products/1'],
        ['DELETE', '/api/v1/products/1'],
        ['PATCH', '/api/v1/products/1/status'],
        ['GET', '/api/v1/inventory/summary'],
        ['GET', '/api/v1/inventory/movements'],
        ['POST', '/api/v1/inventory/adjustments'],
        ['GET', '/api/v1/customers'],
        ['POST', '/api/v1/customers'],
        ['GET', '/api/v1/customers/1'],
        ['PUT', '/api/v1/customers/1'],
        ['PATCH', '/api/v1/customers/1/status'],
        ['GET', '/api/v1/suppliers'],
        ['POST', '/api/v1/suppliers'],
        ['GET', '/api/v1/suppliers/1'],
        ['PUT', '/api/v1/suppliers/1'],
        ['PATCH', '/api/v1/suppliers/1/status'],
        ['GET', '/api/v1/purchases'],
        ['POST', '/api/v1/purchases'],
        ['GET', '/api/v1/purchases/1'],
        ['PUT', '/api/v1/purchases/1'],
        ['PATCH', '/api/v1/purchases/1/receive'],
        ['PATCH', '/api/v1/purchases/1/cancel'],
        ['GET', '/api/v1/invoices'],
        ['POST', '/api/v1/invoices'],
        ['GET', '/api/v1/invoices/1'],
        ['PUT', '/api/v1/invoices/1'],
        ['PATCH', '/api/v1/invoices/1/finalize'],
        ['PATCH', '/api/v1/invoices/1/cancel'],
        ['GET', '/api/v1/invoices/1/pdf'],
        ['GET', '/api/v1/invoices/1/print'],
        ['GET', '/api/v1/payments'],
        ['POST', '/api/v1/payments'],
        ['GET', '/api/v1/payments/1'],
        ['PATCH', '/api/v1/payments/1/reverse'],
        ['GET', '/api/v1/supplier-payments'],
        ['POST', '/api/v1/supplier-payments'],
        ['GET', '/api/v1/supplier-payments/1'],
        ['PATCH', '/api/v1/supplier-payments/1/reverse'],
        ['GET', '/api/v1/return-sources'],
        ['GET', '/api/v1/sales-returns'],
        ['POST', '/api/v1/sales-returns'],
        ['GET', '/api/v1/sales-returns/1'],
        ['GET', '/api/v1/purchase-returns'],
        ['POST', '/api/v1/purchase-returns'],
        ['GET', '/api/v1/purchase-returns/1'],
        ['GET', '/api/v1/expense-categories'],
        ['GET', '/api/v1/expenses'],
        ['POST', '/api/v1/expenses'],
        ['GET', '/api/v1/expenses/1'],
        ['PUT', '/api/v1/expenses/1'],
        ['GET', '/api/v1/reports/sales'],
        ['GET', '/api/v1/reports/purchases'],
        ['GET', '/api/v1/reports/inventory'],
        ['GET', '/api/v1/reports/profit-loss'],
        ['GET', '/api/v1/reports/gst'],
        ['GET', '/api/v1/reports/customer-outstanding'],
        ['GET', '/api/v1/reports/supplier-outstanding'],
        ['GET', '/api/v1/reports/expenses'],
        ['GET', '/api/v1/reports/sales/pdf'],
        ['GET', '/api/v1/settings/company'],
        ['PUT', '/api/v1/settings/company'],
        ['POST', '/api/v1/settings/company/logo'],
        ['GET', '/api/v1/settings/company/logo'],
        ['GET', '/api/v1/settings/invoice'],
        ['PUT', '/api/v1/settings/invoice'],
        ['GET', '/api/v1/settings/application'],
        ['PUT', '/api/v1/settings/application'],
        ['GET', '/api/v1/backup/history'],
        ['POST', '/api/v1/backup'],
        ['GET', '/api/v1/backup/test/download'],
        ['POST', '/api/v1/backup/test/restore'],
        ['DELETE', '/api/v1/backup/test'],
    ];

    testCase('All ' . count($protectedRoutes) . ' protected routes reject unauthenticated requests with 401', function () use ($router, $protectedRoutes): void {
        foreach ($protectedRoutes as [$method, $path]) {
            $threw = false;
            try {
                ob_start();
                $router->dispatch(new Request($method, $path));
                ob_end_clean();
            } catch (UnauthorizedException) {
                ob_end_clean();
                $threw = true;
            }
            if (!$threw) {
                throw new RuntimeException("Route {$method} {$path} allowed unauthenticated access!");
            }
        }
    });

    // 3. Invalid and expired session tokens rejected on business routes
    testCase('Invalid Bearer token rejected on business route with 401', function () use ($router): void {
        $threw = false;
        try {
            ob_start();
            $router->dispatch(new Request('GET', '/api/v1/dashboard', [], [], [], ['authorization' => 'Bearer ' . str_repeat('a', 64)]));
            ob_end_clean();
        } catch (UnauthorizedException) {
            ob_end_clean();
            $threw = true;
        }
        if (!$threw) {
            throw new RuntimeException('Expected UnauthorizedException for invalid token');
        }
    });

    testCase('Expired session token rejected on business route with 401', function () use ($router, &$createdSessionTokens): void {
        $expiredToken = bin2hex(random_bytes(32));
        $createdSessionTokens[] = $expiredToken;
        $dir = AuthService::getSessionDirectory();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir . DIRECTORY_SEPARATOR . $expiredToken . '.json', json_encode([
            'user' => ['id' => 999999, 'username' => 'expired', 'role' => 'admin'],
            'expires_at' => time() - 60,
        ]));

        $threw = false;
        try {
            ob_start();
            $router->dispatch(new Request('GET', '/api/v1/products', [], [], [], ['authorization' => 'Bearer ' . $expiredToken]));
            ob_end_clean();
        } catch (UnauthorizedException) {
            ob_end_clean();
            $threw = true;
        }
        if (!$threw) {
            throw new RuntimeException('Expected UnauthorizedException for expired token');
        }
    });

    // Create temporary admin & cashier users in DB for authenticated + role tests
    $adminRoleId = (int) $pdo->query("SELECT id FROM roles WHERE slug = 'admin' LIMIT 1")->fetchColumn();
    $cashierRoleId = (int) ($pdo->query("SELECT id FROM roles WHERE slug != 'admin' LIMIT 1")->fetchColumn() ?: $adminRoleId);
    $suffix = bin2hex(random_bytes(4));
    $hash = password_hash('TestPass123!', PASSWORD_BCRYPT);

    $stmt = $pdo->prepare('INSERT INTO users (role_id, full_name, username, email, password_hash, is_active) VALUES (?, ?, ?, ?, ?, 1)');
    $stmt->execute([$adminRoleId, 'Temp Admin', 'tmp_admin_' . $suffix, "tmp_admin_{$suffix}@example.com", $hash]);
    $createdUserIds[] = (int) $pdo->lastInsertId();

    $stmt->execute([$cashierRoleId, 'Temp Cashier', 'tmp_cashier_' . $suffix, "tmp_cashier_{$suffix}@example.com", $hash]);
    $cashierId = (int) $pdo->lastInsertId();
    $createdUserIds[] = $cashierId;

    $authService = new AuthService();
    $adminSession = $authService->login('tmp_admin_' . $suffix, 'TestPass123!');
    $adminToken = $adminSession['token'];
    $createdSessionTokens[] = $adminToken;

    $cashierSession = $authService->login('tmp_cashier_' . $suffix, 'TestPass123!');
    $cashierToken = $cashierSession['token'];
    $createdSessionTokens[] = $cashierToken;

    // 4. Valid authenticated requests succeed on business routes
    testCase('Authenticated admin can access business routes (dashboard, products, reports)', function () use ($router, $adminToken): void {
        $headers = ['authorization' => 'Bearer ' . $adminToken];
        foreach (['/api/v1/dashboard', '/api/v1/products', '/api/v1/reports/sales'] as $path) {
            ob_start();
            $router->dispatch(new Request('GET', $path, [], [], [], $headers));
            $out = ob_get_clean();
            $json = json_decode((string) $out, true);
            if (!is_array($json) || ($json['success'] ?? false) !== true) {
                throw new RuntimeException("Authenticated access failed for {$path}");
            }
        }
    });

    // 5. Non-admin can access business routes, but gets 403 on admin-only settings/backup
    if ($cashierRoleId !== $adminRoleId) {
        testCase('Authenticated non-admin can access business routes but gets 403 on admin routes', function () use ($router, $cashierToken): void {
            $headers = ['authorization' => 'Bearer ' . $cashierToken];
            ob_start();
            $router->dispatch(new Request('GET', '/api/v1/dashboard', [], [], [], $headers));
            $out = ob_get_clean();
            $json = json_decode((string) $out, true);
            if (!is_array($json) || ($json['success'] ?? false) !== true) {
                throw new RuntimeException('Non-admin should be able to access dashboard');
            }

            foreach (['/api/v1/settings/company', '/api/v1/backup/history'] as $adminPath) {
                $threw = false;
                try {
                    ob_start();
                    $router->dispatch(new Request('GET', $adminPath, [], [], [], $headers));
                    ob_end_clean();
                } catch (ForbiddenException) {
                    ob_end_clean();
                    $threw = true;
                }
                if (!$threw) {
                    throw new RuntimeException("Expected 403 Forbidden for non-admin on {$adminPath}");
                }
            }
        });
    }

    // 6. Logout invalidates token and subsequent business access fails with 401
    testCase('Logout invalidates session token and blocks subsequent business access', function () use ($router, $adminToken): void {
        $headers = ['authorization' => 'Bearer ' . $adminToken];
        ob_start();
        $router->dispatch(new Request('POST', '/api/v1/auth/logout', [], [], [], $headers));
        $out = ob_get_clean();
        $json = json_decode((string) $out, true);
        if (!is_array($json) || ($json['success'] ?? false) !== true) {
            throw new RuntimeException('Expected logout to succeed');
        }

        $threw = false;
        try {
            ob_start();
            $router->dispatch(new Request('GET', '/api/v1/dashboard', [], [], [], $headers));
            ob_end_clean();
        } catch (UnauthorizedException) {
            ob_end_clean();
            $threw = true;
        }
        if (!$threw) {
            throw new RuntimeException('Expected 401 after logout');
        }
    });
} finally {
    foreach ($createdSessionTokens as $tok) {
        $f = AuthService::getSessionDirectory() . DIRECTORY_SEPARATOR . $tok . '.json';
        if (file_exists($f)) {
            @unlink($f);
        }
    }
    if ($createdUserIds !== []) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $pdo->exec("DELETE FROM users WHERE id IN ({$in})");
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
