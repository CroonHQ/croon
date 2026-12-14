<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Panel sessions, API tokens for agents and integrations, and failed sign-in
 * attempts. Secrets are stored only as SHA-256 hashes.
 */
final readonly class CreateAuthTables implements Migration
{
    public function id(): string
    {
        return '2026_11_14_000002_create_auth_tables';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('sessions') . ' (
                token_hash CHAR(64) NOT NULL PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                last_used_at VARCHAR(19) NOT NULL,
                expires_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('api_tokens') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                token_hash CHAR(64) NOT NULL UNIQUE,
                name VARCHAR(191) NOT NULL,
                role VARCHAR(20) NOT NULL,
                read_only SMALLINT NOT NULL,
                created_by CHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                last_used_at VARCHAR(19) NULL
            )' . $connection->tableOptions(),
        );

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('login_attempts') . ' (
                key_hash CHAR(64) NOT NULL PRIMARY KEY,
                failures INTEGER NOT NULL,
                first_failed_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
    }
}
