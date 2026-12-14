<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The hashes of every refresh token an agent connection already replaced
 * (`spent_refresh_tokens`), kept while the connection lasts, so any of
 * them coming back ends it, not only the one replaced last. The one each
 * connection kept so far (`previous_refresh_hash`) is copied in.
 */
final readonly class CreateSpentRefreshTokensTable implements Migration
{
    public function id(): string
    {
        return '2026_12_11_000042_create_spent_refresh_tokens';
    }

    public function up(Connection $connection): void
    {
        $spent = $connection->table('spent_refresh_tokens');
        $connection->execute(
            "CREATE TABLE IF NOT EXISTS {$spent} (
                refresh_hash CHAR(64) NOT NULL PRIMARY KEY,
                connection_id CHAR(36) NOT NULL
            )" . $connection->tableOptions(),
        );
        $connection->createIndex('spent_refresh_tokens_connection', 'spent_refresh_tokens', ['connection_id']);
        $connection->execute(
            "INSERT INTO {$spent} (refresh_hash, connection_id)"
            . ' SELECT previous_refresh_hash, id FROM ' . $connection->table('agent_connections')
            . " WHERE previous_refresh_hash IS NOT NULL AND previous_refresh_hash NOT IN (SELECT refresh_hash FROM {$spent})",
        );
    }
}
