<?php

declare(strict_types=1);

namespace Croon\Schema\Seeders;

use Croon\Database\Connection;
use Croon\Support\Timestamp;
use DateTimeImmutable;

/**
 * The production seeders this installation has run (`schema_seeders`), by
 * the ID of the record each carries: whether it created the record or
 * skipped it because it was already there, where, when, by whom (a person
 * or an API token, named as the operation log names them), and in which
 * job. A seeder is recorded in the transaction that creates its record, so
 * it never runs twice, and one recorded stays done: a record an editor
 * deletes afterwards is not created again.
 */
final readonly class SeederLog
{
    public const string CREATED = 'created';

    public const string SKIPPED = 'skipped';

    public function __construct(private Connection $connection) {}

    /**
     * Which of `$ids` are recorded.
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    public function recorded(array $ids): array
    {
        $recorded = [];

        foreach (array_chunk($ids, 200) as $chunk) {
            $parameters = [];

            foreach ($chunk as $index => $id) {
                $parameters["id{$index}"] = $id;
            }

            $rows = $this->connection->fetchAll(
                'SELECT id FROM ' . $this->connection->table('schema_seeders') . ' WHERE id IN (:' . implode(', :', array_keys($parameters)) . ')',
                $parameters,
            );

            foreach ($rows as $row) {
                if (is_string($row['id'] ?? null)) {
                    $recorded[$row['id']] = true;
                }
            }
        }

        return $recorded;
    }

    /**
     * Records a seeder as run, with its outcome (`created` or `skipped`).
     *
     * @param  array{type: string, id: string, name: string}  $actor
     */
    public function record(Seeder $seeder, string $outcome, ?string $jobId, string $environment, array $actor, DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('schema_seeders')
            . ' (id, file, model_id, outcome, job_id, environment, actor_type, actor_id, actor_name, ran_at)'
            . ' VALUES (:id, :file, :model, :outcome, :job, :environment, :actor_type, :actor_id, :actor_name, :ran_at)',
            [
                'id' => $seeder->id,
                'file' => mb_substr($seeder->file, 0, 191),
                'model' => $seeder->modelId,
                'outcome' => $outcome,
                'job' => $jobId,
                'environment' => $environment,
                'actor_type' => $actor['type'],
                'actor_id' => $actor['id'],
                'actor_name' => mb_substr($actor['name'], 0, 191),
                'ran_at' => Timestamp::format($at),
            ],
        );
    }
}
