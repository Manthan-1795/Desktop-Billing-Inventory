<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Config\Env;

final class Logger
{
    private const SENSITIVE_KEYS = [
        'password',
        'password_hash',
        'pass',
        'db_pass',
        'token',
        'secret',
        'authorization',
        'api_key',
    ];

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('WARNING', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    public static function getLogDirectory(): string
    {
        $configured = trim(Env::get('APP_LOG_DIR', ''));
        if ($configured !== '') {
            return $configured;
        }

        $appData = getenv('APPDATA');
        if (is_string($appData) && $appData !== '') {
            return rtrim($appData, '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'logs';
        }

        return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'logs';
    }

    private static function write(string $level, string $message, array $context): void
    {
        $dir = self::getLogDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }

        $sanitized = self::redact($context);
        $contextJson = $sanitized === []
            ? ''
            : ' ' . json_encode($sanitized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $line = sprintf("[%s] [%s] %s%s%s", gmdate('Y-m-d H:i:s'), $level, $message, $contextJson, PHP_EOL);
        $file = $dir . DIRECTORY_SEPARATOR . 'app-' . gmdate('Y-m-d') . '.log';
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    private static function redact(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            if (in_array($lowerKey, self::SENSITIVE_KEYS, true)) {
                $result[$key] = '[REDACTED]';
                continue;
            }
            $result[$key] = is_array($value) ? self::redact($value) : $value;
        }
        return $result;
    }
}
