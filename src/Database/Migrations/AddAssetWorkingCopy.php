<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The working copy of an image too large for the server to process: its
 * width, height, and media type, all null for an asset without one, as
 * every asset stored before copies existed.
 */
final readonly class AddAssetWorkingCopy implements Migration
{
    public function id(): string
    {
        return '2026_11_18_000021_add_asset_working_copy';
    }

    public function up(Connection $connection): void
    {
        $connection->addColumn('assets', 'copy_width', 'INTEGER NULL');
        $connection->addColumn('assets', 'copy_height', 'INTEGER NULL');
        $connection->addColumn('assets', 'copy_mime', 'VARCHAR(100) NULL');
    }
}
