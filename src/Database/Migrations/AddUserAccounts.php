<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * People's accounts beyond the first admin: each person's `status`
 * (existing people stay `active`) and last sign-in, custom roles
 * (`roles`), and one-time invitation and password reset links
 * (`user_links`, secrets stored only as SHA-256 hashes). Role columns
 * widen to hold a custom role's UUID.
 */
final readonly class AddUserAccounts implements Migration
{
    public function id(): string
    {
        return '2026_11_16_000011_add_user_accounts';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();

        $connection->addColumn('users', 'status', "VARCHAR(20) NOT NULL DEFAULT 'active'");
        $connection->addColumn('users', 'last_sign_in_at', 'VARCHAR(19) NULL');
        $connection->widenColumn('users', 'role', 'VARCHAR(36) NOT NULL');
        $connection->widenColumn('api_tokens', 'role', 'VARCHAR(36) NOT NULL');

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('roles') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                description VARCHAR(500) NOT NULL,
                permissions VARCHAR(500) NOT NULL,
                scope {$document} NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )" . $connection->tableOptions(),
        );

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('user_links') . ' (
                token_hash CHAR(64) NOT NULL PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                purpose VARCHAR(20) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                expires_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
        $connection->createIndex('user_links_user', 'user_links', ['user_id']);
    }
}
