<?php

declare(strict_types=1);

namespace Croon\Database\Migrations;

use Croon\Database\Connection;
use Croon\Database\Migration;

/**
 * Long work done in resumable batches, such as converting the values of a
 * field: its state, where the next batch starts (`checkpoint`), its
 * progress, and its report. `revision` changes with every save, so a batch
 * that started from an older copy cannot overwrite a newer one.
 * `active_subject` holds the subject while the job has not ended, and its
 * unique index keeps a second active job off the same subject. `stale`
 * marks a check that content written meanwhile may have outdated.
 * `job_values` remembers the values a job has seen, to find clashes.
 */
final readonly class CreateJobsTable implements Migration
{
    public function id(): string
    {
        return '2026_11_16_000007_create_jobs';
    }

    public function up(Connection $connection): void
    {
        $document = $connection->documentType();

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('jobs') . " (
                id CHAR(36) NOT NULL PRIMARY KEY,
                kind VARCHAR(50) NOT NULL,
                subject VARCHAR(100) NOT NULL,
                active_subject VARCHAR(100) NULL,
                state VARCHAR(20) NOT NULL,
                revision INTEGER NOT NULL,
                stale SMALLINT NOT NULL,
                input {$document} NOT NULL,
                checkpoint VARCHAR(191) NULL,
                processed INTEGER NOT NULL,
                total INTEGER NOT NULL,
                report {$document} NOT NULL,
                data {$document} NOT NULL,
                error VARCHAR(191) NULL,
                created_by VARCHAR(36) NOT NULL,
                created_at VARCHAR(19) NOT NULL,
                updated_at VARCHAR(19) NOT NULL
            )" . $connection->tableOptions(),
        );
        $connection->createIndex('jobs_subject', 'jobs', ['subject', 'state']);
        $connection->createIndex('jobs_active_subject', 'jobs', ['active_subject'], unique: true);

        $connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $connection->table('job_values') . ' (
                job_id CHAR(36) NOT NULL,
                value_hash CHAR(32) NOT NULL,
                record_id CHAR(36) NOT NULL,
                PRIMARY KEY (job_id, value_hash)
            )' . $connection->tableOptions(),
        );
    }
}
