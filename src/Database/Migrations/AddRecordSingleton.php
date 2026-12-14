<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The model whose one record a singleton record is (`singleton_model_id`),
 * under a unique index, so the database itself refuses a second record of
 * a singleton when two requests create one at once and both counted none.
 * Other records leave it NULL, which a unique index never compares. Records
 * that were there keep NULL too: the count before each create still
 * refuses a second record while they exist, and no ID is rewritten.
 */
final readonly class AddRecordSingleton implements Migration
{
    public function id(): string
    {
        return '2026_12_11_000043_add_record_singleton';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('records', 'singleton_model_id', 'VARCHAR(20) NULL');
        $connection->createIndex('records_singleton', 'records', ['singleton_model_id'], unique: true);
    }
}
