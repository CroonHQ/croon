<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The schema migrations an installation has run (`schema_migrations`):
 * one row per migration file, by its ID, written in the transaction that
 * finishes it, so a migration never runs twice. `applied_at` is set once
 * the schema it leads to is applied too; until then a failed apply left
 * it run but waiting (see `MigrationLog`). `job_id` is null for one
 * written by a change made without a job. `models` lists the models its
 * steps change, whose records stay locked while it waits.
 */
final readonly class CreateSchemaMigrationsTable implements Migration
{
    public function id(): string
    {
        return '2026_11_22_000025_create_schema_migrations';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('schema_migrations') . ' (
                id VARCHAR(64) NOT NULL PRIMARY KEY,
                file VARCHAR(191) NOT NULL,
                models ' . $connection->documentType() . ' NOT NULL,
                job_id CHAR(36) NULL,
                environment VARCHAR(20) NOT NULL,
                actor_type VARCHAR(10) NOT NULL,
                actor_id CHAR(36) NOT NULL,
                actor_name VARCHAR(191) NOT NULL,
                summary ' . $connection->documentType() . ' NOT NULL,
                ran_at VARCHAR(19) NOT NULL,
                applied_at VARCHAR(19) NULL
            )' . $connection->tableOptions(),
        );
    }
}
