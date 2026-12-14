<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Settings kept in the database rather than in schema files, so they can
 * change while the structure is locked: `settings` holds the project's
 * settings (name, logo, accent colour, dashboard note) as one JSON value per
 * name, and `user_preferences` each person's preferences as one JSON
 * document. Neither holds the environment or schema editing, which only
 * `config.php` sets.
 */
final readonly class CreateSettingsTables implements Migration
{
    public function id(): string
    {
        return '2026_11_16_000008_create_settings';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('settings') . " (
                name VARCHAR(50) NOT NULL PRIMARY KEY,
                value {$document} NOT NULL,
                updated_by VARCHAR(36) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )" . $connection->tableOptions(),
        );

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('user_preferences') . " (
                user_id CHAR(36) NOT NULL PRIMARY KEY,
                preferences {$document} NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )" . $connection->tableOptions(),
        );
    }
}
