<?php

declare(strict_types=1);

namespace Croon\Deploys;

use Croon\Database\Connection;
use UnexpectedValueException;

/**
 * The builds sites reported to their deploys (`deploy_builds`), the
 * newest `KEEP` of each deploy, and what telling them apart needs: the
 * received run of the deploy a new build follows, and where the change
 * log stands now.
 */
final readonly class DeployBuildRepository
{
    /** Builds kept per deploy; older ones are pruned as new ones arrive. */
    public const int KEEP = 20;

    public function __construct(private Connection $connection) {}

    /**
     * The deploy's newest build, under way or ended.
     */
    public function latest(string $deployId): ?DeployBuild
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('deploy_builds') . ' WHERE deploy_id = :deploy ORDER BY id DESC LIMIT 1',
            ['deploy' => $deployId],
        )[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Saves how a build under way ended.
     */
    public function finish(DeployBuild $build): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('deploy_builds') . ' SET status = :status, reason = :reason, finished_at = :finished_at, updated_at = :updated_at WHERE id = :id',
            ['id' => $build->id, 'status' => $build->status->value, 'reason' => $build->reason, 'finished_at' => $build->finishedAt, 'updated_at' => $build->updatedAt],
        );
    }

    /**
     * Saves a new build, and prunes the deploy's oldest.
     */
    public function insert(DeployBuild $build): void
    {
        $table = $this->connection->table('deploy_builds');
        $this->connection->execute(
            "INSERT INTO {$table} (id, deploy_id, status, source, run_id, reason, start_position, started_at, finished_at, updated_at)"
            . ' VALUES (:id, :deploy, :status, :source, :run, :reason, :position, :started_at, :finished_at, :updated_at)',
            [
                'id' => $build->id,
                'status' => $build->status->value,
                'reason' => $build->reason,
                'finished_at' => $build->finishedAt,
                'updated_at' => $build->updatedAt,
                'deploy' => $build->deployId,
                'source' => $build->source->value,
                'run' => $build->runId,
                'position' => $build->startPosition,
                'started_at' => $build->startedAt,
            ],
        );
        $boundary = $this->connection->fetchValue(
            "SELECT id FROM {$table} WHERE deploy_id = :deploy ORDER BY id DESC LIMIT 1 OFFSET " . self::KEEP,
            ['deploy' => $build->deployId],
        );

        if (is_string($boundary)) {
            $this->connection->execute("DELETE FROM {$table} WHERE deploy_id = :deploy AND id <= :boundary", ['deploy' => $build->deployId, 'boundary' => $boundary]);
        }
    }

    /**
     * Deletes a deploy's builds, with the deploy.
     */
    public function deleteFor(string $deployId): void
    {
        $this->connection->execute('DELETE FROM ' . $this->connection->table('deploy_builds') . ' WHERE deploy_id = :deploy', ['deploy' => $deployId]);
    }

    /**
     * The run of the deploy a build reported now follows: the newest one
     * whose hook answered 2xx since `$since`, and that no build followed
     * yet: its ID.
     *
     * @return array{id: string}|null
     */
    public function unclaimedRun(string $deployId, string $since): ?array
    {
        $row = $this->connection->fetchAll(
            'SELECT id FROM ' . $this->connection->table('webhook_deliveries')
            . " WHERE webhook_id = :deploy AND status = 'succeeded' AND last_attempt_at >= :since"
            . ' AND id NOT IN (SELECT run_id FROM ' . $this->connection->table('deploy_builds') . ' WHERE deploy_id = :claimed AND run_id IS NOT NULL)'
            . ' ORDER BY id DESC LIMIT 1',
            ['deploy' => $deployId, 'claimed' => $deployId, 'since' => $since],
        )[0] ?? null;

        if ($row === null || ! is_string($row['id'] ?? null)) {
            return null;
        }

        return ['id' => $row['id']];
    }

    /**
     * The change log's last position: every change up to it is committed.
     */
    public function position(): int
    {
        $value = $this->connection->fetchValue('SELECT value FROM ' . $this->connection->table('sync_state') . " WHERE name = 'last_change'");

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function hydrate(array $row): DeployBuild
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Deploy build row has no "%s".', $column));
        $optional = static fn(string $column): ?string => is_string($row[$column] ?? null) ? $row[$column] : null;

        return new DeployBuild(
            id: $text('id'),
            deployId: $text('deploy_id'),
            status: BuildStatus::tryFrom($text('status')) ?? BuildStatus::Building,
            source: BuildSource::tryFrom($text('source')) ?? BuildSource::External,
            runId: $optional('run_id'),
            reason: $optional('reason'),
            startPosition: is_numeric($row['start_position'] ?? null) ? (int) $row['start_position'] : null,
            startedAt: $optional('started_at'),
            finishedAt: $optional('finished_at'),
            updatedAt: $text('updated_at'),
        );
    }
}
