<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use App\Config\Env;

Env::load(__DIR__);

$projectRoot = dirname(__DIR__);

return [
    'paths' => [
        'migrations' => Env::get('PHINX_MIGRATIONS_DIR', $projectRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations'),
        'seeds' => Env::get('PHINX_SEEDS_DIR', $projectRoot . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'seeds'),
    ],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => 'development',
        'development' => [
            'adapter' => 'mysql',
            'host' => Env::get('DB_HOST', '127.0.0.1'),
            'name' => Env::get('DB_NAME', 'inventory_billing_db'),
            'user' => Env::get('DB_USER', 'billing_app'),
            'pass' => Env::get('DB_PASS', ''),
            'port' => (int) Env::get('DB_PORT', '3306'),
            'charset' => Env::get('DB_CHARSET', 'utf8mb4'),
            'collation' => 'utf8mb4_unicode_ci',
        ],
        'testing' => [
            'adapter' => 'mysql',
            'host' => Env::get('DB_HOST', '127.0.0.1'),
            'name' => Env::get('TEST_DB_NAME', 'inventory_billing_test_db'),
            'user' => Env::get('DB_USER', 'billing_app'),
            'pass' => Env::get('DB_PASS', ''),
            'port' => (int) Env::get('DB_PORT', '3306'),
            'charset' => Env::get('DB_CHARSET', 'utf8mb4'),
            'collation' => 'utf8mb4_unicode_ci',
        ],
    ],
    'version_order' => 'creation',
];
