<?php

declare(strict_types=1);

use App\Config\Env;
use Phinx\Seed\AbstractSeed;

final class AdminUserSeeder extends AbstractSeed
{
    public function getDependencies(): array
    {
        return [
            'ReferenceDataSeeder',
        ];
    }

    public function run(): void
    {
        $password = Env::get('ADMIN_SETUP_PASSWORD', '');
        if ($password === '') {
            $this->output->writeln('<comment>AdminUserSeeder skipped: ADMIN_SETUP_PASSWORD is not set.</comment>');
            return;
        }

        $name = Env::get('ADMIN_SETUP_NAME', 'Administrator');
        $username = Env::get('ADMIN_SETUP_USERNAME', 'admin');
        $email = Env::get('ADMIN_SETUP_EMAIL', '');
        $emailValue = $email !== '' ? $email : null;

        $pdo = $this->getAdapter()->getConnection();

        $roleStmt = $pdo->prepare('SELECT id FROM roles WHERE slug = ? LIMIT 1');
        $roleStmt->execute(['admin']);
        $roleId = $roleStmt->fetchColumn();
        if ($roleId === false) {
            throw new RuntimeException('Admin role not found. Run ReferenceDataSeeder first.');
        }

        $checkStmt = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $checkStmt->execute([$username]);
        if ($checkStmt->fetchColumn() !== false) {
            $this->output->writeln('<info>AdminUserSeeder: admin user already exists, skipping.</info>');
            return;
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $insertStmt = $pdo->prepare(
            'INSERT INTO users (role_id, full_name, username, email, password_hash, is_active) VALUES (?, ?, ?, ?, ?, 1)'
        );
        $insertStmt->execute([(int) $roleId, $name, $username, $emailValue, $hash]);
        $this->output->writeln('<info>AdminUserSeeder: initial admin user created.</info>');
    }
}
