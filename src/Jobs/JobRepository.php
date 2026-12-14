<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Config\DatabaseDriver;
use Croon\Database\Connection;
use Croon\Operations\OperationConflict;
use Croon\Schema\CanonicalJson;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use PDOException;

/**
 * Stores jobs. A batch locks its job's row (`lock()`) before it reads
 * anything, and saves the job in the transaction of the work it did, only
 * if nobody saved it meanwhile (`revision`), so batches of one job never
 * overlap and a batch that fails leaves no trace and runs again from the
 * same checkpoint.
 *
 * Locks are taken with an UPDATE that changes nothing: on MySQL it locks
 * the matching rows until the transaction ends; on SQLite it takes the
 * database's write lock, which serializes every writer.
 */
final readonly class JobRepository
{
    /** SQLSTATE of a row refused by a unique index, on both drivers. */
    private const string DUPLICATE = '23000';

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    /**
     * Creates a job in `$state` that will process `$total` items, or returns
     * null when another job that has not ended holds `$subject`.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $report  its report before the first batch
     */
    public function create(string $kind, string $subject, JobState $state, array $input, int $total, string $actorId, array $report = []): ?Job
    {
        $now = Timestamp::format($this->clock->now());
        $job = new Job(Uuid::v7(), $kind, $subject, $state, $input, null, 0, $total, $report, [], null, $actorId, $now, $now, 1);

        try {
            $this->connection->execute(
                'INSERT INTO ' . $this->connection->table('jobs')
                . ' (id, kind, subject, active_subject, state, revision, stale, input, checkpoint, processed, total, report, data, error, created_by, created_at, updated_at)'
                . ' VALUES (:id, :kind, :subject, :active, :state, 1, 0, :input, NULL, 0, :total, :report, :data, NULL, :actor, :now, :now)',
                [
                    'id' => $job->id,
                    'kind' => $kind,
                    'subject' => $subject,
                    'active' => $state->isActive() ? $subject : null,
                    'state' => $state->value,
                    'input' => self::encode($input),
                    'total' => $total,
                    'report' => self::encode($report),
                    'data' => '{}',
                    'actor' => $actorId,
                    'now' => $now,
                ],
            );
        } catch (PDOException $exception) {
            if ((string) $exception->getCode() === self::DUPLICATE) {
                return null;
            }

            throw $exception;
        }

        return $job;
    }

    public function find(string $id): ?Job
    {
        $row = $this->connection->fetchAll('SELECT * FROM ' . $this->connection->table('jobs') . ' WHERE id = :id', ['id' => $id])[0] ?? null;

        return $row === null ? null : Job::fromRow($row);
    }

    /**
     * The job, locked until the transaction ends, so no other batch or
     * confirmation of it runs meanwhile.
     */
    public function lock(string $id): ?Job
    {
        $this->connection->execute('UPDATE ' . $this->connection->table('jobs') . ' SET revision = revision WHERE id = :id', ['id' => $id]);

        return $this->find($id);
    }

    /**
     * Locks the job that has not ended on `$subject`, if any, until the
     * transaction ends: a write to the subject then waits for a batch or a
     * confirmation of that job, and they wait for it.
     */
    public function lockSubject(string $subject): void
    {
        $this->connection->execute('UPDATE ' . $this->connection->table('jobs') . ' SET revision = revision WHERE active_subject = :subject', ['subject' => $subject]);
    }

    /**
     * Saves a job read at its `revision`.
     *
     * @throws OperationConflict `job_changed` when the job was saved since it was read
     */
    public function save(Job $job): Job
    {
        $now = Timestamp::format($this->clock->now());
        $saved = $this->connection->execute(
            'UPDATE ' . $this->connection->table('jobs')
            . ' SET state = :state, active_subject = :active, revision = :next, checkpoint = :checkpoint, processed = :processed,'
            . ' total = :total, report = :report, data = :data, error = :error, updated_at = :now'
            . ' WHERE id = :id AND revision = :revision',
            [
                'state' => $job->state->value,
                'active' => $job->state->isActive() ? $job->subject : null,
                'next' => $job->revision + 1,
                'checkpoint' => $job->checkpoint,
                'processed' => $job->processed,
                'total' => $job->total,
                'report' => self::encode($job->report),
                'data' => self::encode($job->data),
                'error' => $job->error === null ? null : mb_substr($job->error, 0, 191),
                'now' => $now,
                'id' => $job->id,
                'revision' => $job->revision,
            ],
        );

        if ($saved !== 1) {
            throw new OperationConflict('job_changed');
        }

        if ($job->state !== JobState::Checking) {
            $this->forgetValues($job->id);
        }

        return $job->saved($now, $job->revision + 1);
    }

    /**
     * Notes that content the job's check read has changed. It does not
     * count as a save: batches keep their revision.
     */
    public function markStale(string $id): void
    {
        $this->connection->execute('UPDATE ' . $this->connection->table('jobs') . ' SET stale = 1 WHERE id = :id', ['id' => $id]);
    }

    /**
     * Notes that `$recordId` holds the value hashed as `$hash`, and returns
     * the other record that already held it, if any.
     */
    public function claimValue(string $jobId, string $hash, string $recordId): ?string
    {
        $holder = $this->connection->fetchValue(
            'SELECT record_id FROM ' . $this->connection->table('job_values') . ' WHERE job_id = :job AND value_hash = :hash',
            ['job' => $jobId, 'hash' => $hash],
        );

        if (is_string($holder)) {
            return $holder === $recordId ? null : $holder;
        }

        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('job_values') . ' (job_id, value_hash, record_id) VALUES (:job, :hash, :record)',
            ['job' => $jobId, 'hash' => $hash, 'record' => $recordId],
        );

        return null;
    }

    /**
     * Jobs in one of `$states`, oldest first, of `$kind` (one kind, or any
     * of a list) and on `$subject` when given.
     *
     * With `$lock`, the rows are read as they are now, not as the
     * transaction first saw the database, and stay locked until it ends
     * (`FOR UPDATE` on MySQL; on SQLite every read sees the latest data
     * once the transaction writes, and its write lock already serializes).
     *
     * @param  list<JobState>  $states
     * @param  string|list<string>|null  $kind
     * @return list<Job>
     */
    public function inStates(array $states, string|array|null $kind = null, ?string $subject = null, bool $lock = false): array
    {
        $parameters = [];

        foreach ($states as $index => $state) {
            $parameters["state{$index}"] = $state->value;
        }

        $where = $states === [] ? '1 = 0' : 'state IN (:' . implode(', :', array_keys($parameters)) . ')';
        $where .= self::kindCondition(is_string($kind) ? [$kind] : $kind, $parameters);

        if ($subject !== null) {
            $where .= ' AND subject = :subject';
            $parameters['subject'] = $subject;
        }

        return array_map(Job::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('jobs') . " WHERE {$where} ORDER BY id"
            . ($lock && $this->connection->driver === DatabaseDriver::Mysql ? ' FOR UPDATE' : ''),
            $parameters,
        ));
    }

    /**
     * The latest jobs, newest first, on `$subject` and of one of `$kinds`
     * when given.
     *
     * @param  list<string>|null  $kinds
     * @return list<Job>
     */
    public function latest(int $limit, ?string $subject = null, ?array $kinds = null): array
    {
        $parameters = $subject === null ? [] : ['subject' => $subject];
        $where = ($subject === null ? '1 = 1' : 'subject = :subject') . self::kindCondition($kinds, $parameters);

        return array_map(Job::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('jobs') . " WHERE {$where} ORDER BY id DESC LIMIT " . max(1, $limit),
            $parameters,
        ));
    }

    /**
     * ` AND kind IN (...)` for `$kinds`, adding their parameters; nothing
     * for null (any kind).
     *
     * @param  list<string>|null  $kinds
     * @param  array<string, scalar|null>  $parameters
     */
    private static function kindCondition(?array $kinds, array &$parameters): string
    {
        if ($kinds === null) {
            return '';
        }

        $names = [];

        foreach ($kinds as $index => $kind) {
            $parameters["kind{$index}"] = $kind;
            $names[] = ":kind{$index}";
        }

        return $names === [] ? ' AND 1 = 0' : ' AND kind IN (' . implode(', ', $names) . ')';
    }

    /**
     * Values are only needed while a job checks.
     */
    private function forgetValues(string $jobId): void
    {
        $this->connection->execute('DELETE FROM ' . $this->connection->table('job_values') . ' WHERE job_id = :job', ['job' => $jobId]);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private static function encode(array $value): string
    {
        return CanonicalJson::encode((object) $value);
    }
}
