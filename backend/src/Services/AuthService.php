<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\ConflictException;
use App\Exceptions\UnauthorizedException;
use App\Exceptions\ValidationException;
use App\Helpers\Logger;
use PDO;

final class AuthService
{
    private const SESSION_TTL_SECONDS = 43200; // 12 hours

    public static function getSessionDirectory(): string
    {
        $configured = trim(Env::get('APP_SESSION_DIR', ''));
        if ($configured !== '') {
            return $configured;
        }
        $appData = getenv('APPDATA');
        if (is_string($appData) && $appData !== '') {
            return rtrim($appData, '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'sessions';
        }
        return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'sessions';
    }

    public function status(?string $token): array
    {
        $pdo = Database::connect();
        $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $session = $token ? $this->validateToken($token) : null;

        return [
            'needs_setup' => $userCount === 0,
            'authenticated' => $session !== null,
            'user' => $session ? $session['user'] : null,
        ];
    }

    public function setupAdmin(array $data): array
    {
        $pdo = Database::connect();
        $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($userCount > 0) {
            throw new ConflictException('Initial administrator setup has already been completed.');
        }

        $roleStmt = $pdo->prepare("SELECT id, name, slug FROM roles WHERE slug = 'admin' LIMIT 1");
        $roleStmt->execute();
        $role = $roleStmt->fetch();
        if ($role === false) {
            throw new ValidationException(['role' => ['Admin role not found. Run database seeders first.']]);
        }

        $hash = password_hash($data['password'], PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            'INSERT INTO users (role_id, full_name, username, email, password_hash, is_active) VALUES (?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            (int) $role['id'],
            $data['full_name'],
            $data['username'],
            $data['email'] ?? null,
            $hash,
        ]);

        $userId = (int) $pdo->lastInsertId();
        Logger::info('auth.admin_setup', ['user_id' => $userId, 'username' => $data['username']]);
        return $this->issueSession([
            'id' => $userId,
            'full_name' => $data['full_name'],
            'username' => $data['username'],
            'email' => $data['email'] ?? null,
            'role' => $role['slug'],
            'role_name' => $role['name'],
        ]);
    }

    public function login(string $usernameOrEmail, string $password): array
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'SELECT u.id, u.full_name, u.username, u.email, u.password_hash, u.is_active, r.slug AS role, r.name AS role_name
             FROM users u
             INNER JOIN roles r ON r.id = u.role_id
             WHERE u.username = :u OR u.email = :e
             LIMIT 1'
        );
        $stmt->execute(['u' => $usernameOrEmail, 'e' => $usernameOrEmail]);
        $user = $stmt->fetch();

        if ($user === false || !password_verify($password, (string) $user['password_hash'])) {
            Logger::warning('auth.login_failed', ['username' => $usernameOrEmail]);
            throw new UnauthorizedException('Invalid username or password.');
        }

        if (!(bool) $user['is_active']) {
            Logger::warning('auth.login_inactive', ['username' => $usernameOrEmail]);
            throw new UnauthorizedException('User account is inactive.');
        }

        $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int) $user['id']]);
        Logger::info('auth.login_success', ['user_id' => (int) $user['id'], 'role' => (string) $user['role']]);

        return $this->issueSession([
            'id' => (int) $user['id'],
            'full_name' => (string) $user['full_name'],
            'username' => (string) $user['username'],
            'email' => $user['email'],
            'role' => (string) $user['role'],
            'role_name' => (string) $user['role_name'],
        ]);
    }

    public function logout(?string $token): void
    {
        if (!$token) {
            return;
        }
        $file = $this->sessionFilePath($token);
        if ($file !== null && is_file($file)) {
            @unlink($file);
            Logger::info('auth.logout');
        }
    }

    public function validateToken(string $token): ?array
    {
        $file = $this->sessionFilePath($token);
        if ($file === null || !is_file($file)) {
            return null;
        }

        $raw = @file_get_contents($file);
        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['expires_at'], $data['user'])) {
            return null;
        }

        if ((int) $data['expires_at'] < time()) {
            @unlink($file);
            return null;
        }

        return $data;
    }

    public function issueSession(array $user, ?int $ttlSeconds = null): array
    {
        $dir = self::getSessionDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create session directory.');
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = time() + ($ttlSeconds ?? self::SESSION_TTL_SECONDS);
        $payload = [
            'user' => $user,
            'created_at' => time(),
            'expires_at' => $expiresAt,
        ];

        file_put_contents($dir . DIRECTORY_SEPARATOR . $token . '.json', json_encode($payload), LOCK_EX);

        return [
            'token' => $token,
            'expires_at' => gmdate('c', $expiresAt),
            'user' => $user,
        ];
    }

    private function sessionFilePath(string $token): ?string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        return self::getSessionDirectory() . DIRECTORY_SEPARATOR . $token . '.json';
    }
}
