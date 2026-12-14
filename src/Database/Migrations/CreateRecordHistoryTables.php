<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * A record's history and its schedule. `record_revisions` keeps a copy of
 * the draft, with its languages and status, after every save, publication,
 * and unpublication, with who made it and why; the newest of each record
 * come first by their time-ordered IDs. `record_schedules` holds the
 * publications and unpublications planned for a time, at most one of each
 * per record, how often an unexpected error stopped one, and why one
 * failed; the runner looks up what is due by time.
 */
final readonly class CreateRecordHistoryTables implements Migration
{
    public function id(): string
    {
        return '2026_11_22_000028_create_record_history_tables';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('record_revisions') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                record_id CHAR(36) NOT NULL,
                model_id VARCHAR(20) NOT NULL,
                action VARCHAR(20) NOT NULL,
                origin VARCHAR(20) NOT NULL,
                status VARCHAR(10) NOT NULL,
                draft {$document} NOT NULL,
                draft_locales VARCHAR(500) NULL,
                actor_id VARCHAR(36) NULL,
                created_at VARCHAR(19) NOT NULL
            )" . $connection->tableOptions(),
        );
        $connection->createIndex('record_revisions_record', 'record_revisions', ['record_id', 'id']);

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('record_schedules') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                record_id CHAR(36) NOT NULL,
                model_id VARCHAR(20) NOT NULL,
                action VARCHAR(10) NOT NULL,
                due_at VARCHAR(19) NOT NULL,
                actor_type VARCHAR(10) NOT NULL,
                actor_id VARCHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                claimed_until VARCHAR(19) NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                failed_at VARCHAR(19) NULL,
                errors {$document} NULL
            )" . $connection->tableOptions(),
        );
        $connection->createIndex('record_schedules_record', 'record_schedules', ['record_id', 'action'], unique: true);
        $connection->createIndex('record_schedules_due', 'record_schedules', ['due_at']);
    }
}
