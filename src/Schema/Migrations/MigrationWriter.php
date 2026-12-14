<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Closure;
use Croon\Config\Environment;
use Croon\Support\Clock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Writes the migration of a change made in the panel that touches stored
 * content (a field converted, its translation turned on or off, a model
 * deleted), when the change completes, and records it as run here: this
 * installation already did the work, or had no records to do it on.
 * Other installations, which may have records, run it before applying the
 * files that carry it. `$jobId` is null for a change made without a job.
 */
final readonly class MigrationWriter
{
    public function __construct(
        private MigrationFiles $files,
        private MigrationLog $log,
        private Environment $environment,
        private Clock $clock,
    ) {}

    /**
     * An ID for a migration made now (see `SchemaMigration::newId()`),
     * after every migration already written: one made within the same
     * second as the last is dated a second later, so file order stays the
     * order they were made in.
     */
    public function newId(): string
    {
        $utc = new DateTimeZone('UTC');
        $now = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $this->clock->now()->setTimezone($utc)->format('Y-m-d H:i:s'), $utc);
        $migrations = $this->files->read()['migrations'];
        $last = $migrations === [] ? false : DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $migrations[count($migrations) - 1]->createdAt, $utc);

        if ($now === false) {
            return SchemaMigration::newId($this->clock->now());
        }

        return SchemaMigration::newId($last !== false && $last >= $now ? $last->modify('+1 second') : $now);
    }

    /**
     * Writes the migration, unless its file is there already, and records
     * it as run and applied, unless it already is: completing a change
     * that runs again after a failure writes each once. Returns what
     * removes the file it wrote, for when the change itself cannot be
     * written (see `SchemaEditor::change()`).
     *
     * @param  array{type: string, id: string, name: string}  $actor
     * @param  list<array<string, mixed>>  $outcomes  what each step did here
     */
    public function write(SchemaMigration $migration, ?string $jobId, array $actor, array $outcomes): Closure
    {
        $wrote = $this->files->write($migration);
        $this->log->record($migration, $jobId, $this->environment->value, $actor, ['origin' => 'written', 'steps' => $outcomes], $this->clock->now(), applied: true);

        return function () use ($wrote, $migration): void {
            if ($wrote) {
                $this->files->remove($migration);
            }
        };
    }
}
