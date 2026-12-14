<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The version of each record's draft (`version`), a number that grows each
 * time the draft changes, so a save made from an older version is refused
 * instead of silently replacing what someone else saved since (see
 * `RecordOperation::assertCurrent()`). Existing records start at 1.
 */
final readonly class AddRecordVersion implements Migration
{
    public function id(): string
    {
        return '2026_12_09_000041_add_record_version';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('records', 'version', 'INTEGER NOT NULL DEFAULT 1');
    }
}
