<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Whether each asset is a sample file (`sample`): an image drawn for
 * sample records, or a file uploaded to try a site with, which removing
 * samples takes once nothing uses it. Assets that were there are not
 * samples.
 */
final readonly class AddAssetSample implements Migration
{
    public function id(): string
    {
        return '2026_11_23_000034_add_asset_sample';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('assets', 'sample', 'SMALLINT NOT NULL DEFAULT 0');
        $connection->createIndex('assets_sample', 'assets', ['sample']);
    }
}
