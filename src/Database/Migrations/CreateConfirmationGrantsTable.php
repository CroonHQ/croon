<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The "do not ask again" people give agents (`confirmation_grants`): one
 * row per API token and destructive operation, with when it lapses.
 */
final readonly class CreateConfirmationGrantsTable implements Migration
{
    public function id(): string
    {
        return '2026_11_22_000030_create_confirmation_grants';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('confirmation_grants') . ' (
                token_id CHAR(36) NOT NULL,
                operation VARCHAR(100) NOT NULL,
                expires_at VARCHAR(19) NOT NULL,
                PRIMARY KEY (token_id, operation)
            )' . $connection->tableOptions(),
        );
    }
}
