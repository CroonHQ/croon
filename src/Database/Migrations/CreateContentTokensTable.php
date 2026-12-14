<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Tokens that sites use to read the Content API; they never reach the admin
 * API. Secrets are stored only as SHA-256 hashes.
 */
final readonly class CreateContentTokensTable implements Migration
{
    public function id(): string
    {
        return '2026_11_14_000006_create_content_tokens';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('content_tokens') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                token_hash CHAR(64) NOT NULL UNIQUE,
                name VARCHAR(191) NOT NULL,
                preview SMALLINT NOT NULL,
                created_by CHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                last_used_at VARCHAR(19) NULL
            )' . $connection->tableOptions(),
        );
    }
}
