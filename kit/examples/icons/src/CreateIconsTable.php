<?php

declare(strict_types=1);

namespace Acme\Icons;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The extension's own table, `icons_icons`: each icon of the set by its
 * name. Its name starts with the extension's, which is how backups know it.
 */
final readonly class CreateIconsTable implements Migration
{
    public function id(): string
    {
        return 'icons.2026_12_09_000001_create_icons';
    }

    public function up(Connection $connection): void
    {
        // Names compare byte by byte on MySQL too, as they do on SQLite.
        $binary = $connection->binaryCollation();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table(Icons::TABLE) . " (
                name VARCHAR(40){$binary} NOT NULL PRIMARY KEY,
                label VARCHAR(80) NOT NULL,
                svg TEXT NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            )" . $connection->tableOptions(),
        );
    }
}
