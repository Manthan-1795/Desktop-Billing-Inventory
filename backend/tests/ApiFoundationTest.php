<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\BadRequestException;
use App\Exceptions\ExceptionHandler;
use App\Exceptions\MethodNotAllowedException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Helpers\Logger;
use App\Http\Request;
use App\Routes\Router;
use App\Validators\Validator;

Env::load(dirname(__DIR__));

$passed = 0;
$failed = 0;

function assertTrue(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

// 1. Router HTTP methods (GET, POST, PUT, PATCH, DELETE) & route parameters
$router = new Router();
$router->group('/api/v1', static function (Router $v1): void {
    $v1->get('/items/{id:\d+}', static function (Request $req): void {
        echo 'GET:' . $req->param('id');
    });
    $v1->post('/items', static function (Request $req): void {
        echo 'POST:' . ($req->input('name') ?? '');
    });
    $v1->put('/items/{id}', static function (Request $req): void {
        echo 'PUT:' . $req->param('id');
    });
    $v1->patch('/items/{id}', static function (Request $req): void {
        echo 'PATCH:' . $req->param('id');
    });
    $v1->delete('/items/{id}', static function (Request $req): void {
        echo 'DELETE:' . $req->param('id');
    });
});

ob_start();
$router->dispatch(new Request('GET', '/api/v1/items/42'));
$out = ob_get_clean();
assertTrue($out === 'GET:42', 'Router GET with numeric route parameter');

ob_start();
$router->dispatch(new Request('POST', '/api/v1/items', [], ['name' => 'Widget']));
$out = ob_get_clean();
assertTrue($out === 'POST:Widget', 'Router POST with JSON body');

foreach (['PUT', 'PATCH', 'DELETE'] as $verb) {
    ob_start();
    $router->dispatch(new Request($verb, '/api/v1/items/99'));
    $out = ob_get_clean();
    assertTrue($out === "{$verb}:99", "Router {$verb} with route parameter");
}

// 2. Unknown route (404) & Unsupported HTTP method (405)
$got404 = false;
try {
    $router->dispatch(new Request('GET', '/api/v1/does-not-exist'));
} catch (NotFoundException $e) {
    $got404 = $e->getStatusCode() === 404;
}
assertTrue($got404, 'Router throws NotFoundException (404) on unknown route');

$got405 = false;
try {
    $router->dispatch(new Request('DELETE', '/api/v1/items'));
} catch (MethodNotAllowedException $e) {
    $got405 = $e->getStatusCode() === 405 && in_array('POST', $e->getAllowedMethods(), true);
}
assertTrue($got405, 'Router throws MethodNotAllowedException (405) on unsupported method');

// 3. Invalid JSON payload
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/api/v1/items';
$_SERVER['CONTENT_TYPE'] = 'application/json';
$gotBadJson = false;
try {
    Request::capture('{invalid-json');
} catch (BadRequestException $e) {
    $gotBadJson = $e->getStatusCode() === 400;
}
assertTrue($gotBadJson, 'Request::capture rejects malformed JSON with 400');

// 4. Validator rules (valid + invalid)
$valid = Validator::validate([
    'name' => '  Steel Bolt  ',
    'qty' => '2.500',
    'price' => '199.95',
    'count' => 5,
    'email' => null,
    'date' => '2026-12-18',
    'type' => 'intra_state',
], [
    'name' => 'required|string|min:2|max:50',
    'qty' => 'required|decimal:3|positive',
    'price' => 'required|decimal:2|min_value:0',
    'count' => 'required|integer|positive',
    'email' => 'nullable|email',
    'date' => 'required|date',
    'type' => 'required|in:intra_state,inter_state',
]);
assertTrue($valid['name'] === 'Steel Bolt' && $valid['email'] === null, 'Validator accepts valid DECIMAL, date, enum, nullable');

$gotValidationError = false;
try {
    Validator::validate([
        'name' => 'A',
        'qty' => '0',
        'price' => '10.999',
        'email' => 'not-an-email',
        'date' => '2026-02-30',
        'type' => 'invalid',
    ], [
        'name' => 'required|string|min:2',
        'qty' => 'required|decimal:3|positive',
        'price' => 'required|decimal:2',
        'email' => 'required|email',
        'date' => 'required|date',
        'type' => 'required|in:intra_state,inter_state',
    ]);
} catch (ValidationException $e) {
    $errs = $e->getErrors();
    $gotValidationError = $e->getStatusCode() === 422
        && isset($errs['name'], $errs['qty'], $errs['price'], $errs['email'], $errs['date'], $errs['type']);
}
assertTrue($gotValidationError, 'Validator rejects invalid inputs with 422 field errors');

// 5. Safe PDOException handling (no credentials or SQL leaked)
ob_start();
ExceptionHandler::handle(new PDOException('SQLSTATE[HY000] [1045] Access denied for user billing_app'));
$errJson = ob_get_clean();
$decodedErr = json_decode($errJson, true);
assertTrue(
    is_array($decodedErr)
    && $decodedErr['success'] === false
    && !str_contains($errJson, 'billing_app')
    && !str_contains($errJson, 'SQLSTATE'),
    'ExceptionHandler hides PDO credentials and SQL details'
);

// 6. Database transaction rollback verification (isolated without leaving test data)
$pdo = Database::connect();
$beforeCount = (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
$rolledBack = false;
try {
    Database::transaction(static function (PDO $conn): void {
        $stmt = $conn->prepare('INSERT INTO categories (name, description, is_active) VALUES (?, ?, 1)');
        $stmt->execute(['__TX_ROLLBACK_TEST__', 'Temporary rollback check']);
        throw new RuntimeException('Simulated failure');
    });
} catch (RuntimeException $e) {
    $rolledBack = true;
}
$afterCount = (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
assertTrue($rolledBack && $beforeCount === $afterCount, 'Database::transaction rolls back on exception');

// 7. Logger redaction verification (using temporary log dir)
$tmpLogDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_test_logs_' . uniqid();
$_ENV['APP_LOG_DIR'] = $tmpLogDir;
Logger::error('Test redaction', ['password' => 'secret123', 'user' => 'admin']);
$logFiles = glob($tmpLogDir . DIRECTORY_SEPARATOR . 'app-*.log') ?: [];
$logContent = $logFiles !== [] ? (string) file_get_contents($logFiles[0]) : '';
foreach ($logFiles as $f) {
    @unlink($f);
}
@rmdir($tmpLogDir);
unset($_ENV['APP_LOG_DIR']);
assertTrue(
    str_contains($logContent, '[REDACTED]') && !str_contains($logContent, 'secret123'),
    'Logger redacts sensitive keys and writes timestamped entries'
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
