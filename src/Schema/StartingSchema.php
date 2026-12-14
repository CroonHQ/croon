<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Config\Environment;
use Croon\Schema\Migrations\MigrationFiles;
use Croon\Schema\Migrations\MigrationLog;
use Croon\Schema\Migrations\SchemaMigration;
use Croon\Schema\Seeders\Seeder;
use Croon\Schema\Seeders\SeederFiles;
use Croon\Schema\Seeders\SeederLog;
use Croon\Support\Clock;

/**
 * Applies the schema files of an installation being restored from a
 * package as its starting schema, directly. A fresh installation has no
 * content to protect or migrate, so there is no backup and no check: its
 * migrations are recorded as skipped, as the first apply of any
 * installation records them, and its production seeders as skipped too,
 * since the content they would create arrives with the package. The apply
 * is listed in the schema's history like any other, with what the
 * installation was made from as its origin.
 *
 * Running it again records nothing twice (migrations, seeders, or the
 * history entry, by the job), so a batch that failed after it can be run
 * again.
 */
final readonly class StartingSchema
{
    public function __construct(
        private SchemaFiles $files,
        private SchemaEditor $editor,
        private MigrationFiles $migrationFiles,
        private MigrationLog $migrations,
        private SeederFiles $seederFiles,
        private SeederLog $seeders,
        private SchemaApplications $history,
        private Environment $environment,
        private Clock $clock,
    ) {}

    /**
     * @param  array{type: string, id: string, name: string}  $actor
     * @param  ApplicationOrigin  $origin  what the installation is made from, as its history entry says
     * @return array{models: int, migrations: int, seeders: int}
     *
     * @throws SchemaInvalid when the files, a migration, or a seeder do not read
     */
    public function apply(string $jobId, array $actor, ApplicationOrigin $origin): array
    {
        $migrations = $this->migrationFiles->read();
        $seeders = $this->seederFiles->read();

        if ($migrations['errors'] !== [] || $seeders['errors'] !== []) {
            throw new SchemaInvalid($migrations['errors'] + $seeders['errors']);
        }

        $applied = $this->editor->applyPending($this->files->load()->hash(), function (?Schema $applied, Schema $files, ?string $from) use ($jobId, $actor, $origin, $migrations, $seeders): void {
            $now = $this->clock->now();

            foreach ($migrations['migrations'] as $migration) {
                $this->migrations->record($migration, $jobId, $this->environment->value, $actor, ['origin' => 'skipped'], $now, applied: true);
            }

            $recorded = $this->seeders->recorded(array_map(static fn(Seeder $seeder): string => $seeder->id, $seeders['seeders']));

            foreach ($seeders['seeders'] as $seeder) {
                if (! isset($recorded[$seeder->id])) {
                    $this->seeders->record($seeder, SeederLog::SKIPPED, $jobId, $this->environment->value, $actor, $now);
                }
            }

            // A batch run again after a failure that kept the entry lists the apply once.
            if ($this->history->hasJob($jobId)) {
                return;
            }

            $this->history->record(
                $jobId,
                $this->environment->value,
                $actor,
                $from,
                $files->hash(),
                array_map(static fn(PendingChange $change): array => $change->jsonSerialize(), $applied === null ? [] : SchemaDiff::compare($applied, $files)),
                'known',
                null,
                0,
                $now,
                array_map(static fn(SchemaMigration $migration): array => [
                    'id' => $migration->id,
                    'file' => $migration->file,
                    'description' => $migration->description,
                    'skipped' => true,
                ], $migrations['migrations']),
                $origin,
            );
        });

        return ['models' => count($applied->models()), 'migrations' => count($migrations['migrations']), 'seeders' => count($seeders['seeders'])];
    }
}
