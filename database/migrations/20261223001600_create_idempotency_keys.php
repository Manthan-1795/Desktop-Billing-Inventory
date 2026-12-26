<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateIdempotencyKeys extends AbstractMigration
{
    public function change(): void
    {
        // An older SQL backup can replace phinxlog but leave this newer table intact.
        if ($this->isMigratingUp() && $this->hasTable('idempotency_keys')) {
            $columns = array_column($this->fetchAll('SHOW COLUMNS FROM idempotency_keys'), 'Type', 'Field');
            $required = [
                'id' => 'bigint unsigned',
                'idempotency_key' => 'varchar(128)',
                'endpoint' => 'varchar(120)',
                'request_hash' => 'char(64)',
                'status' => "enum('processing','completed','failed')",
                'response_code' => 'smallint unsigned',
                'response_body' => 'mediumtext',
                'expires_at' => 'datetime',
                'created_at' => 'timestamp',
                'updated_at' => 'timestamp',
            ];
            $unique = [];
            foreach ($this->fetchAll('SHOW INDEX FROM idempotency_keys') as $index) {
                if ((int) $index['Non_unique'] === 0 && $index['Sub_part'] === null) {
                    $unique[$index['Key_name']][$index['Seq_in_index']] = $index['Column_name'];
                }
            }
            if (array_diff_assoc($required, $columns)
                || !in_array([1 => 'idempotency_key', 2 => 'endpoint'], $unique, true)) {
                throw new RuntimeException('Existing idempotency_keys schema is incompatible. Review the restored database.');
            }
            return;
        }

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
