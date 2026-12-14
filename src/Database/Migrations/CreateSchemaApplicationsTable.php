<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The history of applied schema changes: one row each time the pending
 * changes of the files were applied, with where, by whom, from which hash
 * to which, what changed, the backup made before, and how many records
 * were left invalid. Identifiers follow time, so they page newest first.
 */
final readonly class CreateSchemaApplicationsTable implements Migration
{
    public function id(): string
    {
        return '2026_11_21_000024_create_schema_applications';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('schema_applications') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                job_id CHAR(36) NOT NULL,
                environment VARCHAR(20) NOT NULL,
                actor_type VARCHAR(10) NOT NULL,
                actor_id CHAR(36) NOT NULL,
                actor_name VARCHAR(191) NOT NULL,
                from_hash VARCHAR(191) NULL,
                to_hash VARCHAR(191) NOT NULL,
                summary ' . $connection->documentType() . ' NOT NULL,
                backup VARCHAR(191) NULL,
                invalid_records INTEGER NOT NULL,
                created_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
    }
}
