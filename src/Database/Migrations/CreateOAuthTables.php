<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * What signing an agent in with OAuth keeps: the clients that asked
 * (`oauth_clients`, registered here or read from their metadata
 * document), the authorization codes waiting to be exchanged
 * (`oauth_codes`, minutes at most), and the agents people connected
 * (`agent_connections`), each with the role it works with and the hashes
 * of its current access and refresh tokens.
 */
final readonly class CreateOAuthTables implements Migration
{
    public function id(): string
    {
        return '2026_11_22_000031_create_oauth_tables';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();
        $options = $connection->tableOptions();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('oauth_clients') . " (
                id CHAR(64) NOT NULL PRIMARY KEY,
                client_id {$document} NOT NULL,
                kind VARCHAR(12) NOT NULL,
                name VARCHAR(191) NOT NULL,
                redirect_uris {$document} NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                fetched_at VARCHAR(19) NULL
            )" . $options,
        );
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('oauth_codes') . " (
                code_hash CHAR(64) NOT NULL PRIMARY KEY,
                client_key CHAR(64) NOT NULL,
                redirect_uri {$document} NOT NULL,
                code_challenge VARCHAR(128) NOT NULL,
                user_id CHAR(36) NOT NULL,
                role VARCHAR(100) NOT NULL,
                destructive VARCHAR(10) NOT NULL,
                expires_at VARCHAR(19) NOT NULL
            )" . $options,
        );
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('agent_connections') . ' (
                id CHAR(36) NOT NULL PRIMARY KEY,
                client_key CHAR(64) NOT NULL,
                client_name VARCHAR(191) NOT NULL,
                user_id CHAR(36) NOT NULL,
                role VARCHAR(100) NOT NULL,
                destructive VARCHAR(10) NOT NULL,
                access_hash CHAR(64) NOT NULL,
                access_expires_at VARCHAR(19) NOT NULL,
                refresh_hash CHAR(64) NOT NULL,
                previous_refresh_hash CHAR(64) NULL,
                expires_at VARCHAR(19) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                last_used_at VARCHAR(19) NULL
            )' . $options,
        );
        $connection->createIndex('agent_connections_access', 'agent_connections', ['access_hash']);
        $connection->createIndex('agent_connections_refresh', 'agent_connections', ['refresh_hash']);
        $connection->createIndex('agent_connections_previous', 'agent_connections', ['previous_refresh_hash']);
        $connection->createIndex('agent_connections_user', 'agent_connections', ['user_id']);
    }
}
