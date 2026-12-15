<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Croon\Database\Connection;
use Croon\Support\Timestamp;
use DateTimeImmutable;

/**
 * The schema migrations this installation has run (`schema_migrations`),
 * by ID: where, when, by whom (a person or an API token, named as the
 * operation log names them), in which job, and what each step did. A
 * migration is recorded in the transaction that finishes it, so it never
 * runs twice. The installation that wrote a migration records it too: it
 * did the work while making the change.
 *
 * A migration run by an apply that then failed stays recorded without
 * `applied_at`: its records are converted, but the schema it leads to is
 * not applied yet. Those count as run, never again, and still explain the
 * changes they cover until the next apply records them applied; the
 * records of the models they changed cannot be written meanwhile (see
 * `ConvertingModels`).
 */
final readonly class MigrationLog
{
    public function __construct(private Connection $connection) {}

    /**
     * Each migration recorded, by ID: true once the schema it leads to is
     * applied, false while it waits for an apply.
     *
     * @return array<string, bool>
     */
    public function all(): array
    {
        $recorded = [];

        foreach ($this->connection->fetchAll('SELECT id, applied_at FROM ' . $this->connection->table('schema_migrations')) as $row) {
            if (is_string($row['id'] ?? null)) {
                $recorded[$row['id']] = is_string($row['applied_at'] ?? null);
            }
        }

        return $recorded;
    }

    /**
     * Records a migration as run, unless it already is; `$applied` when the
     * schema it leads to is applied in the same transaction.
     *
     * `$models` are those whose records it changed, by default those its
     * steps name; a step on a block model's field changes the records of
     * the models that hold the block.
     *
     * @param  array{type: string, id: string, name: string}  $actor
     * @param  array<string, mixed>  $summary  what it did: `origin` (`written`, `run`, or `skipped`) and the outcome of each step
     * @param  list<string>|null  $models
     */
    public function record(SchemaMigration $migration, ?string $jobId, string $environment, array $actor, array $summary, DateTimeImmutable $at, bool $applied, ?array $models = null): void
    {
        if (array_key_exists($migration->id, $this->all())) {
            return;
        }

        $now = Timestamp::format($at);
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('schema_migrations')
            . ' (id, file, models, job_id, environment, actor_type, actor_id, actor_name, summary, ran_at, applied_at)'
            . ' VALUES (:id, :file, :models, :job, :environment, :actor_type, :actor_id, :actor_name, :summary, :ran_at, :applied_at)',
            [
                'id' => $migration->id,
                'file' => mb_substr($migration->file, 0, 191),
                'models' => json_encode(array_values(array_unique($models ?? array_map(static fn(MigrationStep $step): string => $step->modelId, $migration->steps))), JSON_THROW_ON_ERROR),
                'job' => $jobId,
                'environment' => $environment,
                'actor_type' => $actor['type'],
                'actor_id' => $actor['id'],
                'actor_name' => mb_substr($actor['name'], 0, 191),
                'summary' => json_encode((object) $summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'ran_at' => $now,
                'applied_at' => $applied ? $now : null,
            ],
        );
    }

    /**
     * The models whose records migrations waiting for an apply changed:
     * their records are in the new shape while the schema still describes
     * the old one, so they cannot be written until the apply ends.
     *
     * @return list<string>
     */
    public function waitingModels(): array
    {
        $models = [];

        foreach ($this->connection->fetchAll('SELECT models FROM ' . $this->connection->table('schema_migrations') . ' WHERE applied_at IS NULL') as $row) {
            $listed = is_string($row['models'] ?? null) ? json_decode($row['models'], true) : null;
            $models = [...$models, ...(is_array($listed) ? array_filter($listed, is_string(...)) : [])];
        }

        return array_values(array_unique($models));
    }

    /**
     * Records the migrations as applied: the schema they lead to was.
     *
     * @param  list<string>  $ids
     */
    public function markApplied(array $ids, DateTimeImmutable $at): void
    {
        foreach ($ids as $id) {
            $this->connection->execute(
                'UPDATE ' . $this->connection->table('schema_migrations') . ' SET applied_at = :now WHERE id = :id AND applied_at IS NULL',
                ['now' => Timestamp::format($at), 'id' => $id],
            );
        }
    }
}
