<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Whether each record is sample content (`sample`): made in development
 * to try a site with, and removed together later. It is indexed with the
 * record's model, so a model's sample records are counted and found
 * without reading the others. Records that were there are not samples.
 */
final readonly class AddRecordSample implements Migration
{
    public function id(): string
    {
        return '2026_11_22_000032_add_record_sample';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('records', 'sample', 'SMALLINT NOT NULL DEFAULT 0');
        $connection->createIndex('records_sample', 'records', ['sample', 'model_id']);
    }
}
