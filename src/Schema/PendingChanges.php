<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Content\RecordRepository;
use Croon\Schema\Migrations\MigrationPlanner;
use Croon\Schema\Seeders\PendingSeeder;
use Croon\Schema\Seeders\PendingSeeders;

/**
 * What applying the schema files would change: the applied schema, read
 * from its snapshot by the same rules as the files, compared with them
 * (see `SchemaDiff`). An installation that applied nothing yet compares
 * with a schema without models in the files' languages, so every model it
 * was given (an upload before the first change) is listed as added.
 *
 * Installations from before snapshots kept only the applied hash: while
 * their files still match it, the files are the applied schema, and the
 * snapshot is taken from them, once; when they differ, what was applied
 * is unknown, and the baseline says so instead of guessing. Taking the
 * snapshot writes in what is otherwise a read, which is acceptable: it
 * records nothing new, only the files the applied hash already names, in
 * the form every later change writes. It is taken under the schema lock,
 * and in sync is checked again there, so a change to the files made at
 * the same time cannot be recorded with an older hash.
 *
 * A removed model that still has records needs a migration
 * (`needsMigration`): what happens to them is for a migration to decide.
 * That is read here, from the records, so `SchemaDiff` stays structural.
 *
 * The migrations in `schema/migrations/` not run here yet are listed too
 * (`migrations`, see `MigrationPlan::summaries()`), each pending step with
 * the records of its model, and each change that
 * needs a migration says which one covers it (`migration`); a migration
 * file that does not read makes the files invalid, as a model file does.
 *
 * So are the production seeders this installation has not run
 * (`seeders`, see `PendingSeeders`), checked against the files: they run
 * after the files are applied, and a seeder file that does not read makes
 * the files invalid too.
 */
final readonly class PendingChanges
{
    public function __construct(
        private SchemaFiles $files,
        private SchemaState $state,
        private SchemaLock $lock,
        private RecordRepository $records,
        private MigrationPlanner $migrations,
        private PendingSeeders $seeders,
    ) {}

    /**
     * @return array{valid: bool, errors: array<string, string>, errorLines: array<string, int>, hash: string|null, appliedHash: string|null, inSync: bool, baseline: 'known'|'unknown', changes: list<PendingChange>, migrations: list<array<string, mixed>>, seeders: list<PendingSeeder>}
     */
    public function find(): array
    {
        $appliedHash = $this->state->appliedHash();
        $applied = $this->files->applied($this->state);

        try {
            $current = $this->files->load();
        } catch (SchemaInvalid $exception) {
            return ['valid' => false, 'errors' => $exception->errors, 'errorLines' => $exception->lines, 'hash' => null, 'appliedHash' => $appliedHash, 'inSync' => false, 'baseline' => $applied !== null || $appliedHash === null ? 'known' : 'unknown', 'changes' => [], 'migrations' => [], 'seeders' => []];
        }

        if ($appliedHash === null) {
            $applied = new Schema(locales: $current->locales);
        } elseif ($applied === null) {
            $applied = $this->takeSnapshot();
        }

        $plan = $this->migrations->plan($applied, $current, $appliedHash === null);
        $seeders = $this->seeders->find($current);

        return [
            'valid' => $plan->errors === [] && $seeders['errors'] === [],
            'errors' => $plan->errors + $seeders['errors'],
            'errorLines' => [],
            'hash' => $current->hash(),
            'appliedHash' => $this->state->appliedHash(),
            'inSync' => $this->state->inSync($current),
            'baseline' => $applied === null ? 'unknown' : 'known',
            'changes' => $applied === null ? [] : $plan->cover($this->withRecords(SchemaDiff::compare($applied, $current))),
            'migrations' => $plan->summaries($current, $this->recordCounts($plan->models())),
            'seeders' => $seeders['seeders'],
        ];
    }

    /**
     * What applying files that are not here yet (a package's) would change,
     * with the migrations that come with them: its changes, marked as
     * `find()` marks them, and whether they could not be applied
     * (`blocked`), because one needs a migration that does not come or a
     * migration cannot run here. Null when a migration file does not read.
     *
     * @param  array<string, string>  $migrations  their texts, by path under `schema/`
     * @return array{changes: list<PendingChange>, blocked: bool}|null
     */
    public function preview(Schema $applied, Schema $files, array $migrations): ?array
    {
        $plan = $this->migrations->plan($applied, $files, $this->state->appliedHash() === null, $migrations);

        if ($plan->errors !== []) {
            return null;
        }

        $changes = $plan->cover($this->withRecords(SchemaDiff::compare($applied, $files)));

        return [
            'changes' => $changes,
            'blocked' => $plan->blocked() !== [] || array_filter($changes, static fn(PendingChange $change): bool => $change->blocksApply()) !== [],
        ];
    }

    /**
     * The changes, with each removed model that has records needing a
     * migration.
     *
     * @param  list<PendingChange>  $changes
     * @return list<PendingChange>
     */
    public function withRecords(array $changes): array
    {
        return array_map(
            fn(PendingChange $change): PendingChange => $change->kind === PendingChangeKind::ModelRemoved
                && $change->model !== null
                && $this->records->countForModel($change->model->id) > 0
                    ? $change->needingMigration()
                    : $change,
            $changes,
        );
    }

    /**
     * How many records each model has, by model ID.
     *
     * @param  list<string>  $models
     * @return array<string, int>
     */
    private function recordCounts(array $models): array
    {
        $counts = [];

        foreach ($models as $model) {
            $counts[$model] = $this->records->countForModel($model);
        }

        return $counts;
    }

    /**
     * Records the files as the applied schema's snapshot when they still
     * match the applied hash and nobody took it meanwhile; null when they
     * do not, and what was applied is unknown.
     */
    private function takeSnapshot(): ?Schema
    {
        return $this->lock->hold(function (): ?Schema {
            $applied = $this->files->applied($this->state);

            if ($applied !== null) {
                return $applied;
            }

            // The files may have changed since `find()` read them.
            try {
                $current = $this->files->load();
            } catch (SchemaInvalid) {
                return null;
            }

            if (! $this->state->inSync($current)) {
                return null;
            }

            $this->state->markApplied($current);

            return $current;
        });
    }
}
