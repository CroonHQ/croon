<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The schema the database last applied, kept as its files: one row
 * (`applied`) with the canonical text of `project.json` and every model
 * file by path (`files`, a JSON object), their schema hash, and when it was
 * applied. Comparing it with the files on disk lists what is pending.
 * Installations made before it get the row the first time it is needed,
 * when their files still match the applied hash.
 */
final readonly class CreateSchemaSnapshotTable implements Migration
{
    public function id(): string
    {
        return '2026_11_20_000023_create_schema_snapshot';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('schema_snapshot') . ' (
                name VARCHAR(50) NOT NULL PRIMARY KEY,
                hash VARCHAR(191) NOT NULL,
                files ' . $connection->documentType() . ' NOT NULL,
                applied_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
    }
}
