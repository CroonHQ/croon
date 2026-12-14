<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Database\Connection;
use Croon\Schema\CanonicalJson;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use DateTimeImmutable;
use JsonException;

/**
 * The registry of imports (`package_imports`): each import that finished,
 * by the ID of the package it took, with the parts taken, so the same
 * package is recognised when it comes again. Written in the transaction
 * of the import's last batch.
 */
final readonly class PackageImports
{
    public function __construct(private Connection $connection) {}

    /**
     * @param  list<string>  $parts
     * @param  array{type: string, id: string, name: string}  $actor
     * @param  array<string, mixed>  $outcome
     */
    public function record(PackageManifest $manifest, array $parts, ?string $jobId, string $environment, array $actor, array $outcome, DateTimeImmutable $at): void
    {
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('package_imports')
            . ' (id, package_id, type, origin_installation, origin_name, parts, job_id, environment, actor_type, actor_id, actor_name, outcome, imported_at)'
            . ' VALUES (:id, :package, :type, :origin, :origin_name, :parts, :job, :environment, :actor_type, :actor_id, :actor_name, :outcome, :at)',
            [
                'id' => Uuid::v7(),
                'package' => $manifest->packageId,
                'type' => $manifest->type->value,
                'origin' => $manifest->origin['installationId'],
                'origin_name' => mb_substr($manifest->origin['name'], 0, 191),
                'parts' => implode(',', $parts),
                'job' => $jobId,
                'environment' => $environment,
                'actor_type' => $actor['type'],
                'actor_id' => $actor['id'],
                'actor_name' => mb_substr($actor['name'], 0, 191),
                'outcome' => CanonicalJson::encode((object) $outcome),
                'at' => Timestamp::format($at),
            ],
        );
    }

    /**
     * The earlier imports of package `$packageId`, oldest first.
     *
     * @return list<array{parts: list<string>, environment: string, actor: array{type: string, id: string, name: string}, importedAt: string, outcome: array<string, mixed>}>
     */
    public function of(string $packageId): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('package_imports') . ' WHERE package_id = :package ORDER BY imported_at, id',
            ['package' => $packageId],
        );
        $text = static fn(array $row, string $column): string => is_string($row[$column] ?? null) ? $row[$column] : '';

        return array_map(static function (array $row) use ($text): array {
            try {
                $outcome = json_decode($text($row, 'outcome'), true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $outcome = [];
            }

            return [
                'parts' => array_values(array_filter(explode(',', $text($row, 'parts')))),
                'environment' => $text($row, 'environment'),
                'actor' => ['type' => $text($row, 'actor_type'), 'id' => $text($row, 'actor_id'), 'name' => $text($row, 'actor_name')],
                'importedAt' => Timestamp::parse($text($row, 'imported_at'))->format('Y-m-d\TH:i:s\Z'),
                'outcome' => is_array($outcome) ? array_filter($outcome, is_string(...), ARRAY_FILTER_USE_KEY) : [],
            ];
        }, $rows);
    }
}
