<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Audit trail of every change made through the operations engine, by people
 * and by agents alike.
 */
final readonly class CreateOperationLogTable implements Migration
{
    public function id(): string
    {
        return '2026_11_14_000003_create_operation_log';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('operation_log') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                operation VARCHAR(100) NOT NULL,
                actor_type VARCHAR(10) NOT NULL,
                actor_id CHAR(36) NOT NULL,
                actor_name VARCHAR(191) NOT NULL,
                outcome VARCHAR(20) NOT NULL,
                input TEXT NOT NULL,
                error VARCHAR(191) NULL,
                duration_ms INTEGER NOT NULL,
                created_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
    }
}
