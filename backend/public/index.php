<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Env;
use App\Exceptions\ExceptionHandler;
use App\Http\Request;
use App\Middleware\CorsMiddleware;
use App\Routes\Router;

$backendRoot = dirname(__DIR__);
Env::load($backendRoot);

if (!CorsMiddleware::handle()) {
    exit(0);
}

$router = new Router();
$registerRoutes = require dirname(__DIR__) . '/src/Routes/api.php';
$registerRoutes($router);

try {
    $request = Request::capture();
    $router->dispatch($request);
} catch (Throwable $e) {
    ExceptionHandler::handle($e);
}
