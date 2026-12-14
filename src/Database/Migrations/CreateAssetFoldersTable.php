<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Virtual folders of the media library: one row per folder, with its parent
 * (null at the top), and the folder each asset is in (`assets.folder_id`,
 * null for the root, as every asset stored before folders existed starts).
 * Folders only organize the library: an asset's files and URLs never
 * depend on them. `locks` holds one row per kind of change that must run
 * one at a time (`asset_folders`): a change takes its row's lock first.
 */
final readonly class CreateAssetFoldersTable implements Migration
{
    public function id(): string
    {
        return '2026_11_17_000016_create_asset_folders';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('asset_folders') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                parent_id CHAR(36) NULL,
                name VARCHAR(100) NOT NULL,
                created_by VARCHAR(36) NOT NULL,
                updated_by VARCHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
        $connection->createIndex('asset_folders_parent', 'asset_folders', ['parent_id']);
        $connection->addColumn('assets', 'folder_id', 'CHAR(36) NULL');
        $connection->createIndex('assets_folder', 'assets', ['folder_id', 'created_at']);

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('locks') . ' (
                name VARCHAR(50) NOT NULL PRIMARY KEY,
                version BIGINT NOT NULL
            )' . $connection->tableOptions(),
        );
        $exists = $connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('locks') . " WHERE name = 'asset_folders'");

        if ((int) (is_numeric($exists) ? $exists : 0) === 0) {
            $connection->execute('INSERT INTO ' . $connection->table('locks') . " (name, version) VALUES ('asset_folders', 0)");
        }
    }
}
