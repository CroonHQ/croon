<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Database\Connection;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use DateTimeImmutable;
use JsonException;

/**
 * The history of applying pending schema changes (`schema_applications`):
 * where and when, by whom (a person or an API token, named as the operation
 * log names them), from which hash to which, what changed, the migrations
 * that ran for it, the production seeders it ran (`seeders`, added batch by
 * batch after the files are applied), the backup made before, and how many
 * records were left invalid. Its `origin` says what applied it: pending
 * changes, or the starting schema of an installation made from a package
 * or with the example project (see `ApplicationOrigin`); entries from
 * before it was kept read as `apply`. Written in the transaction that
 * applies, so no change is applied without it; an apply that failed or was
 * cancelled before applying shows only in the operation log, and one that
 * failed while seeding lists the seeders it ran.
 */
final readonly class SchemaApplications
{
    public function __construct(private Connection $connection) {}

    /**
     * @param  array{type: string, id: string, name: string}  $actor
     * @param  list<array<string, mixed>>  $changes  as `schema.changes` lists them
     * @param  'known'|'unknown'  $baseline  `unknown` when what was applied before is not known, and the changes could not be listed
     * @param  list<array{id: string, file: string, description: string, steps?: mixed, skipped: bool, outcomes?: list<array<string, int>|null>}>  $migrations  the migrations whose result it applied, with their `steps` as `schema.changes` summarizes them (`skipped` on an installation that applied nothing before) and what each step did to records (`outcomes`, aligned with `steps`: `kept`, `changed`, and `cleared` counts, or `deleted`; null for a step not counted)
     */
    public function record(
        string $jobId,
        string $environment,
        array $actor,
        ?string $fromHash,
        string $toHash,
        array $changes,
        string $baseline,
        ?string $backup,
        int $invalidRecords,
        DateTimeImmutable $at,
        array $migrations = [],
        ApplicationOrigin $origin = ApplicationOrigin::Apply,
    ): void {
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('schema_applications')
            . ' (id, job_id, environment, actor_type, actor_id, actor_name, from_hash, to_hash, summary, backup, invalid_records, created_at)'
            . ' VALUES (:id, :job, :environment, :actor_type, :actor_id, :actor_name, :from_hash, :to_hash, :summary, :backup, :invalid, :created_at)',
            [
                'id' => Uuid::v7(),
                'job' => $jobId,
                'environment' => $environment,
                'actor_type' => $actor['type'],
                'actor_id' => $actor['id'],
                'actor_name' => mb_substr($actor['name'], 0, 191),
                'from_hash' => $fromHash,
                'to_hash' => $toHash,
                'summary' => json_encode(['origin' => $origin->value, 'baseline' => $baseline, 'counts' => self::counts($changes), 'changes' => $changes, 'migrations' => $migrations, 'seeders' => []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'backup' => $backup,
                'invalid' => $invalidRecords,
                'created_at' => Timestamp::format($at),
            ],
        );
    }

    /**
     * Whether job `$jobId` recorded an apply already.
     */
    public function hasJob(string $jobId): bool
    {
        $count = $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $this->connection->table('schema_applications') . ' WHERE job_id = :job', ['job' => $jobId]);

        return (int) (is_numeric($count) ? $count : 0) > 0;
    }

    /**
     * Adds the seeders a batch of the apply job `$jobId` ran to its entry.
     *
     * @param  list<array<string, mixed>>  $seeders  each with its `id`, `file`, `model`, `title`, and `outcome`
     */
    public function addSeeders(string $jobId, array $seeders): void
    {
        if ($seeders === []) {
            return;
        }

        $table = $this->connection->table('schema_applications');
        $row = $this->connection->fetchAll("SELECT id, summary FROM {$table} WHERE job_id = :job", ['job' => $jobId])[0] ?? null;

        if (! is_string($row['id'] ?? null) || ! is_string($row['summary'] ?? null)) {
            return;
        }

        $summary = json_decode($row['summary'], true, 64, JSON_THROW_ON_ERROR);
        $summary = is_array($summary) ? $summary : [];
        $summary['seeders'] = [...(is_array($summary['seeders'] ?? null) ? array_values($summary['seeders']) : []), ...$seeders];
        $this->connection->execute(
            "UPDATE {$table} SET summary = :summary WHERE id = :id",
            ['summary' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'id' => $row['id']],
        );
    }

    /**
     * Entries newest first. `$before` is the id of the last entry of the
     * previous page; identifiers are time-ordered, so they work as a cursor.
     *
     * @return list<array{id: string, jobId: string, environment: string, actor: array{type: string, id: string, name: string}, fromHash: string|null, toHash: string, summary: array{origin: string, baseline: string, counts: array<string, int>, changes: list<mixed>, migrations: list<mixed>, seeders: list<mixed>}, backup: string|null, invalidRecords: int, createdAt: string}>
     */
    public function latest(int $limit, ?string $before = null): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('schema_applications')
            . ($before === null ? '' : ' WHERE id < :before')
            . ' ORDER BY id DESC LIMIT ' . max(1, $limit),
            $before === null ? [] : ['before' => $before],
        );

        return array_map(static function (array $row): array {
            $text = static fn(string $column): string => is_string($row[$column] ?? null) ? $row[$column] : '';

            return [
                'id' => $text('id'),
                'jobId' => $text('job_id'),
                'environment' => $text('environment'),
                'actor' => ['type' => $text('actor_type'), 'id' => $text('actor_id'), 'name' => $text('actor_name')],
                'fromHash' => is_string($row['from_hash'] ?? null) ? $row['from_hash'] : null,
                'toHash' => $text('to_hash'),
                'summary' => self::summary($text('summary')),
                'backup' => is_string($row['backup'] ?? null) ? $row['backup'] : null,
                'invalidRecords' => is_numeric($row['invalid_records'] ?? null) ? (int) $row['invalid_records'] : 0,
                'createdAt' => Timestamp::parse($text('created_at'))->format('Y-m-d\TH:i:s\Z'),
            ];
        }, $rows);
    }

    /**
     * How many changes of each kind, in the order they come.
     *
     * @param  list<array<string, mixed>>  $changes
     * @return array<string, int>
     */
    public static function counts(array $changes): array
    {
        $counts = [];

        foreach ($changes as $change) {
            $kind = is_string($change['kind'] ?? null) ? $change['kind'] : 'unknown';
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @return array{origin: string, baseline: string, counts: array<string, int>, changes: list<mixed>, migrations: list<mixed>, seeders: list<mixed>}
     */
    private static function summary(string $json): array
    {
        try {
            $summary = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $summary = null;
        }

        $counts = is_array($summary) && is_array($summary['counts'] ?? null) ? $summary['counts'] : [];
        $changes = is_array($summary) && is_array($summary['changes'] ?? null) ? $summary['changes'] : [];
        $migrations = is_array($summary) && is_array($summary['migrations'] ?? null) ? $summary['migrations'] : [];
        $seeders = is_array($summary) && is_array($summary['seeders'] ?? null) ? $summary['seeders'] : [];

        $origin = is_array($summary) && is_string($summary['origin'] ?? null) ? ApplicationOrigin::tryFrom($summary['origin']) : null;

        return [
            'origin' => ($origin ?? ApplicationOrigin::Apply)->value,
            'baseline' => is_array($summary) && ($summary['baseline'] ?? null) === 'unknown' ? 'unknown' : 'known',
            'counts' => array_map(static fn(mixed $count): int => is_int($count) ? $count : 0, array_filter($counts, is_string(...), ARRAY_FILTER_USE_KEY)),
            'changes' => array_values($changes),
            'migrations' => array_values($migrations),
            'seeders' => array_values($seeders),
        ];
    }
}
