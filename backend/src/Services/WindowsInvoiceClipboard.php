<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;

final class WindowsInvoiceClipboard
{
    // Only the authenticated, loopback-only billing runtime may change this PC's clipboard.
    public static function available(): bool
    {
        if (PHP_OS_FAMILY !== 'Windows' || PHP_SAPI !== 'cli-server' || !function_exists('proc_open')
            || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || Env::get('APP_HOST') !== '127.0.0.1'
            || Env::get('DBI_LOCAL_SECRET') === '') {
            return false;
        }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        // A packaged file:// renderer can omit Origin. Require the runtime's own client
        // secret as well as the normal authenticated route for that desktop request.
        if ($origin === '') {
            return str_contains($_SERVER['HTTP_USER_AGENT'] ?? '', 'Electron/')
                && hash_equals(Env::get('DBI_LOCAL_SECRET'), $_SERVER['HTTP_X_DBI_CLIENT'] ?? '');
        }
        return $origin === 'null' || (bool) preg_match('#^http://(?:127\.0\.0\.1|localhost):\d{1,5}$#D', $origin);
    }

    public static function copy(string $file): bool
    {
        $directory = realpath(InvoicePdfService::getStorageDirectory());
        if (!self::available() || !$directory || is_link($file) || !is_file($file)
            || dirname((string) realpath($file)) !== $directory
            || !preg_match('/^[a-zA-Z0-9_-]+\.pdf$/D', basename($file))) {
            return false;
        }

        // Pass a single generated path as data on stdin, never as executable command text.
        $script = <<<'PS'
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Windows.Forms
$file = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String([Console]::ReadLine()))
if (![IO.File]::Exists($file)) { exit 1 }
$files = New-Object System.Collections.Specialized.StringCollection
[void]$files.Add($file)
[System.Windows.Forms.Clipboard]::SetFileDropList($files)
PS;
        $powershell = getenv('SystemRoot') . '\System32\WindowsPowerShell\v1.0\powershell.exe';
        if (!is_file($powershell)) {
            return false;
        }
        $process = @proc_open(
            [$powershell, '-NoProfile', '-NonInteractive', '-Sta', '-WindowStyle', 'Hidden', '-Command', $script],
            [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            return false;
        }
        fwrite($pipes[0], base64_encode($file) . "\n");
        fclose($pipes[0]);
        $deadline = microtime(true) + 8;
        while (proc_get_status($process)['running']) {
            if (microtime(true) >= $deadline) {
                proc_terminate($process);
                proc_close($process);
                return false;
            }
            usleep(25000);
        }
        return proc_close($process) === 0;
    }
}
