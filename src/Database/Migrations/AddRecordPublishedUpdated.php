<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * When the published version of each record last changed
 * (`published_updated_at`), which sites read as `meta.updatedAt`, so saving
 * a draft never tells them a record changed. Records published before it
 * existed start with their latest publication.
 */
final readonly class AddRecordPublishedUpdated implements Migration
{
    public function id(): string
    {
        return '2026_12_02_000040_add_record_published_updated';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('records', 'published_updated_at', 'VARCHAR(19) NULL');
        $connection->execute(
            'UPDATE ' . $connection->table('records')
            . ' SET published_updated_at = COALESCE(published_at, updated_at) WHERE published IS NOT NULL',
        );
    }
}
