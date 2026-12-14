<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Panel accounts: one row per person, identified by email.
 */
final readonly class CreateUsersTable implements Migration
{
    public function id(): string
    {
        return '2026_11_14_000001_create_users';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('users') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                email VARCHAR(191) NOT NULL UNIQUE,
                name VARCHAR(191) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                role VARCHAR(20) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
    }
}
