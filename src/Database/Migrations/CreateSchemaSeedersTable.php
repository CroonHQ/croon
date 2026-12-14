<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The production seeders an installation has run (`schema_seeders`): one
 * row per seeder file, by the ID of the record it carries, written in the
 * transaction that creates the record or decides to skip it, so a seeder
 * never runs twice. `outcome` is `created`, or `skipped` when the record
 * was already there.
 */
final readonly class CreateSchemaSeedersTable implements Migration
{
    public function id(): string
    {
        return '2026_11_22_000026_create_schema_seeders';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('schema_seeders') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                file VARCHAR(191) NOT NULL,
                model_id VARCHAR(20) NOT NULL,
                outcome VARCHAR(10) NOT NULL,
                job_id CHAR(36) NULL,
                environment VARCHAR(20) NOT NULL,
                actor_type VARCHAR(10) NOT NULL,
                actor_id CHAR(36) NOT NULL,
                actor_name VARCHAR(191) NOT NULL,
                ran_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
    }
}
