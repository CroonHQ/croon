<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * The change log the sync API reads: one row per write to a record, in
 * commit order. `sync_state` holds the last position handed out
 * (`last_change`), whose row every writer updates first, so on MySQL
 * positions follow commit order too, the last position pruned
 * (`pruned_through`), which tells a cursor older than the log apart, and,
 * made on first use, the log's `epoch`, which backups leave out.
 */
final readonly class CreateContentChangesTable implements Migration
{
    public function id(): string
    {
        return '2026_11_17_000015_create_content_changes';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('content_changes') . ' (
                position BIGINT NOT NULL PRIMARY KEY,
                record_id CHAR(36) NOT NULL,
                model_id VARCHAR(20) NOT NULL,
                kind VARCHAR(20) NOT NULL,
                published SMALLINT NOT NULL,
                changed_at VARCHAR(19) NOT NULL
            )' . $connection->tableOptions(),
        );
        $connection->createIndex('content_changes_changed', 'content_changes', ['changed_at']);

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('sync_state') . ' (
                name VARCHAR(50) NOT NULL PRIMARY KEY,
                value BIGINT NOT NULL
            )' . $connection->tableOptions(),
        );

        foreach (['last_change', 'pruned_through'] as $name) {
            $exists = $connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('sync_state') . ' WHERE name = :name', ['name' => $name]);

            if ((int) (is_numeric($exists) ? $exists : 0) === 0) {
                $connection->execute('INSERT INTO ' . $connection->table('sync_state') . ' (name, value) VALUES (:name, 0)', ['name' => $name]);
            }
        }
    }
}
