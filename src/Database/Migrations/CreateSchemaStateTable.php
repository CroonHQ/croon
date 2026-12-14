<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Which version of the schema files the database reflects, by schema hash.
 */
final readonly class CreateSchemaStateTable implements Migration
{
    public function id(): string
    {
        return '2026_11_14_000004_create_schema_state';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('schema_state') . ' (
                name VARCHAR(50) NOT NULL PRIMARY KEY,
                value VARCHAR(191) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
    }
}
