<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateIdempotencyKeys extends AbstractMigration
{
    public function change(): void
    {
        $table = $this->table('idempotency_keys', ['id' => false, 'primary_key' => ['id']]);
        $table
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('idempotency_key', 'string', ['limit' => 128, 'null' => false])
            ->addColumn('endpoint', 'string', ['limit' => 120, 'null' => false])
            ->addColumn('request_hash', 'char', ['limit' => 64, 'null' => false])
            ->addColumn('status', 'enum', [
                'values' => ['processing', 'completed', 'failed'],
                'default' => 'processing',
                'null' => false,
            ])
            ->addColumn('response_code', 'integer', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::INT_SMALL, 'signed' => false, 'null' => true])
            ->addColumn('response_body', 'text', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM, 'null' => true])
            ->addColumn('expires_at', 'datetime', ['null' => false])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', [
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addIndex(['idempotency_key', 'endpoint'], [
                'unique' => true,
                'name' => 'uq_idempotency_key_endpoint',
            ])
            ->addIndex(['expires_at'], ['name' => 'idx_idempotency_expires'])
            ->create();
    }
}
