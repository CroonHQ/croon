<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Records taken off the site stop counting as pending: unpublishing is a
 * decision, not a change waiting to be reviewed. Nothing stored tells
 * whether such a record was edited after unpublishing, so all of them
 * leave the list, and the next change to one brings it back.
 */
final readonly class ClearUnpublishedPending implements Migration
{
    public function id(): string
    {
        return '2026_11_18_000020_clear_unpublished_pending';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'UPDATE ' . $connection->table('records')
            . ' SET pending = 0 WHERE published IS NULL AND first_published_at IS NOT NULL',
        );
    }
}
