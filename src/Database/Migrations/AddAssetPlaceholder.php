<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * An image's placeholder, the tiny version sites show while it loads, as a
 * data URI, and whether it is still to be made (`placeholder_pending`),
 * as it is for every asset stored before placeholders existed. The index
 * makes looking for one to make cheap once there are none.
 */
final readonly class AddAssetPlaceholder implements Migration
{
    public function id(): string
    {
        return '2026_12_31_000044_add_asset_placeholder';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('assets', 'placeholder', 'TEXT NULL');
        $connection->addColumn('assets', 'placeholder_pending', 'INTEGER NOT NULL DEFAULT 1');
        $connection->createIndex('assets_placeholder_pending', 'assets', ['placeholder_pending', 'kind', 'id']);
    }
}
