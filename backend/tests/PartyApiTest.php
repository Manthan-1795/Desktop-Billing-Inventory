<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Controllers\CustomerController;
use App\Controllers\SupplierController;
use App\Exceptions\ConflictException;
use App\Exceptions\MethodNotAllowedException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Models\CustomerRepository;
use App\Models\SupplierRepository;
use App\Routes\Router;
use App\Services\DashboardService;

Env::load(dirname(__DIR__));

final class PartyTestRollback extends RuntimeException
{
}

$passed = 0;
$failed = 0;

function assertParty(bool $cond, string $label): void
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

$custRepo = new CustomerRepository();
$suppRepo = new SupplierRepository();
$custCtrl = new CustomerController($custRepo);
$suppCtrl = new SupplierController($suppRepo);
$dashService = new DashboardService();

// 1. Unsupported DELETE /api/v1/customers/{id} & /suppliers/{id} return 405
$router = new Router();
$registerRoutes = require dirname(__DIR__) . '/src/Routes/api.php';
$registerRoutes($router);

$gotCust405 = false;
try {
    $router->dispatch(new Request('DELETE', '/api/v1/customers/1'));
} catch (MethodNotAllowedException $e) {
    $gotCust405 = $e->getStatusCode() === 405;
}
assertParty($gotCust405, 'Unsupported DELETE /api/v1/customers/{id} returns 405');

$gotSupp405 = false;
try {
    $router->dispatch(new Request('DELETE', '/api/v1/suppliers/1'));
} catch (MethodNotAllowedException $e) {
    $gotSupp405 = $e->getStatusCode() === 405;
}
assertParty($gotSupp405, 'Unsupported DELETE /api/v1/suppliers/{id} returns 405');

// 2. Invalid ID returns 404
$got404 = false;
try {
    $custCtrl->show(new Request('GET', '/api/v1/customers/9999999', [], [], ['id' => '9999999']));
} catch (NotFoundException $e) {
    $got404 = $e->getStatusCode() === 404;
}
assertParty($got404, 'Non-existent customer ID throws 404 NotFoundException');

// 3. Validation checks (required name, invalid email, invalid GSTIN)
$gotReqErr = false;
try {
    $custCtrl->store(new Request('POST', '/api/v1/customers', [], ['name' => '']));
} catch (ValidationException $e) {
    $gotReqErr = $e->getStatusCode() === 422 && isset($e->getErrors()['name']);
}
assertParty($gotReqErr, 'Customer creation rejects empty name with 422');

$gotEmailErr = false;
try {
    $custCtrl->store(new Request('POST', '/api/v1/customers', [], ['name' => 'Test', 'email' => 'bad-email']));
} catch (ValidationException $e) {
    $gotEmailErr = $e->getStatusCode() === 422 && isset($e->getErrors()['email']);
}
assertParty($gotEmailErr, 'Customer creation rejects invalid email with 422');

$gotGstinErr = false;
try {
    $custCtrl->store(new Request('POST', '/api/v1/customers', [], ['name' => 'Test', 'gstin' => 'INVALIDGSTIN']));
} catch (ValidationException $e) {
    $gotGstinErr = $e->getStatusCode() === 422 && isset($e->getErrors()['gstin']);
}
assertParty($gotGstinErr, 'Customer creation rejects invalid GSTIN with 422');

$gotSuppErr = false;
try {
    $suppCtrl->store(new Request('POST', '/api/v1/suppliers', [], ['name' => '', 'gstin' => 'BAD']));
} catch (ValidationException $e) {
    $gotSuppErr = $e->getStatusCode() === 422 && isset($e->getErrors()['name'], $e->getErrors()['gstin']);
}
assertParty($gotSuppErr, 'Supplier creation validates required name and GSTIN');

// 4. Transactional CRUD, duplicates, search/pagination, status, balances & FK protection
try {
    Database::transaction(static function (PDO $pdo) use (
        $custRepo,
        $suppRepo,
        $custCtrl,
        $suppCtrl,
        $dashService
    ): void {
        // Create Customer
        $custId = $custRepo->create([
            'name' => 'Acme Retail Pvt Ltd',
            'phone' => '+91 98765 43210',
            'email' => 'acme@example.com',
            'gstin' => '27AAPFU0939F1ZV',
            'state_name' => 'Maharashtra',
            'state_code' => '27',
            'billing_address' => 'Pune',
            'shipping_address' => 'Pune',
            'is_active' => true,
            'notes' => 'VIP',
        ]);
        assertParty($custId > 0, 'Customer created successfully');

        // Duplicate customer GSTIN
        $dupCust = false;
        try {
            $custCtrl->store(new Request('POST', '/api/v1/customers', [], [
                'name' => 'Another Co',
                'gstin' => '27AAPFU0939F1ZV',
            ]));
        } catch (ConflictException $e) {
            $dupCust = $e->getStatusCode() === 409;
        }
        assertParty($dupCust, 'Duplicate customer GSTIN rejected with 409');

        // Edit customer
        $custRepo->update($custId, [
            'name' => 'Acme Retail Updated',
            'phone' => '+91 98765 43210',
            'email' => 'acme@example.com',
            'gstin' => '27AAPFU0939F1ZV',
            'state_name' => 'Maharashtra',
            'state_code' => '27',
            'billing_address' => 'Mumbai',
            'shipping_address' => 'Mumbai',
            'is_active' => true,
            'notes' => 'Updated',
        ]);
        $custRow = $custRepo->findById($custId);
        assertParty($custRow['name'] === 'Acme Retail Updated', 'Customer editing updates record');

        // Search & pagination
        $custPage = $custRepo->paginate(['search' => '27AAPFU0939F1ZV', 'page' => 1, 'per_page' => 10]);
        assertParty(count($custPage['items']) === 1 && $custPage['pagination']['total'] === 1, 'Customer search by GSTIN and pagination work');

        // Status toggle
        $custRepo->updateStatus($custId, false);
        assertParty((int) $custRepo->findById($custId)['is_active'] === 0, 'Customer deactivation works');

        // Create Supplier
        $suppId = $suppRepo->create([
            'name' => 'Bharat Steels',
            'contact_person' => 'R. Sharma',
            'phone' => '9822011223',
            'email' => 'sales@bharatsteels.example.com',
            'gstin' => '27AABCU9603R1ZM',
            'state_name' => 'Maharashtra',
            'state_code' => '27',
            'address' => 'Nagpur',
            'is_active' => true,
            'notes' => null,
        ]);
        assertParty($suppId > 0, 'Supplier created successfully');

        // Duplicate supplier email
        $dupSupp = false;
        try {
            $suppCtrl->store(new Request('POST', '/api/v1/suppliers', [], [
                'name' => 'Dup Supplier',
                'email' => 'sales@bharatsteels.example.com',
            ]));
        } catch (ConflictException $e) {
            $dupSupp = $e->getStatusCode() === 409;
        }
        assertParty($dupSupp, 'Duplicate supplier email rejected with 409');

        // Edit, search, status on supplier
        $suppRepo->updateStatus($suppId, false);
        $suppPage = $suppRepo->paginate(['search' => 'Bharat Steels', 'is_active' => 0, 'page' => 1, 'per_page' => 10]);
        assertParty(count($suppPage['items']) === 1, 'Supplier status filter and search work');

        // Outstanding balance & FK protection check
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');
        $pdo->prepare(
            'INSERT INTO invoices (customer_id, invoice_number, invoice_date, customer_name_snapshot, subtotal, taxable_amount, total_amount, paid_amount, balance_amount, payment_status, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$custId, 'PTY-INV-01', $today, 'Acme Retail Updated', 1000.00, 1000.00, 1000.00, 400.00, 600.00, 'partial', 'finalized']);
        $invId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO payments (invoice_id, customer_id, payment_number, payment_date, amount, payment_method, status) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$invId, $custId, 'PTY-PAY-01', $today, 400.00, 'upi', 'completed']);

        $pdo->prepare(
            'INSERT INTO purchases (supplier_id, purchase_number, purchase_date, subtotal, taxable_amount, total_amount, paid_amount, balance_amount, payment_status, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$suppId, 'PTY-PUR-01', $today, 750.00, 750.00, 750.00, 250.00, 500.00, 'partial', 'received']);
        $purId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO supplier_payments (supplier_id, purchase_id, payment_number, payment_date, amount, payment_method, status) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$suppId, $purId, 'PTY-SPAY-01', $today, 250.00, 'bank_transfer', 'completed']);

        $custDetail = $custRepo->findById($custId);
        $custInvs = $custRepo->getRecentInvoices($custId, 5);
        $custPays = $custRepo->getRecentPayments($custId, 5);
        assertParty(
            $custDetail['outstanding_balance'] === '600.00' && count($custInvs) === 1 && count($custPays) === 1,
            'Customer details and outstanding balance (600.00) calculated accurately'
        );

        $suppDetail = $suppRepo->findById($suppId);
        $suppPurs = $suppRepo->getRecentPurchases($suppId, 5);
        $suppPays = $suppRepo->getRecentPayments($suppId, 5);
        assertParty(
            $suppDetail['outstanding_balance'] === '500.00' && count($suppPurs) === 1 && count($suppPays) === 1,
            'Supplier details and outstanding balance (500.00) calculated accurately'
        );

        // FK protection: deleting referenced customer fails
        $fkBlocked = false;
        try {
            $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$custId]);
        } catch (PDOException $e) {
            $fkBlocked = true;
        }
        assertParty($fkBlocked, 'Database FK prevents deleting customer referenced by invoice');

        // Dashboard compatibility
        $dash = $dashService->getDashboardData('7d');
        assertParty(
            $dash['summary']['customer_receivables'] === '600.00' && $dash['summary']['supplier_payables'] === '500.00',
            'Dashboard receivables and payables match party calculations'
        );

        throw new PartyTestRollback();
    });
} catch (PartyTestRollback $ignored) {
    // Expected rollback
}

$leftover = (int) Database::connect()->query("SELECT COUNT(*) FROM customers WHERE gstin = '27AAPFU0939F1ZV'")->fetchColumn();
assertParty($leftover === 0, 'Party test fixtures rolled back cleanly');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
