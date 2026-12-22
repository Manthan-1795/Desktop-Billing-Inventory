<?php

declare(strict_types=1);

namespace App\Config;

use Dotenv\Dotenv;

final class Env
{
    public static function load(string $basePath): void
    {
        if (file_exists($basePath . DIRECTORY_SEPARATOR . '.env')) {
            $dotenv = Dotenv::createImmutable($basePath);
            $dotenv->safeLoad();
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null) {
            return $default;
        }
        return (string) $value;
    }
}
