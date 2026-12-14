<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * When each record was first published (`first_published_at`), which the
 * record editor shows beside its latest publication. Records published
 * before it existed keep NULL: their first publication is not known, and
 * `published_at` only holds the latest.
 */
final readonly class AddRecordFirstPublished implements Migration
{
    public function id(): string
    {
        return '2026_11_16_000010_add_record_first_published';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('records', 'first_published_at', 'VARCHAR(19) NULL');
    }
}
