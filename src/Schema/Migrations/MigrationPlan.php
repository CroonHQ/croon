<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Croon\Schema\CanonicalJson;
use Croon\Schema\PendingChange;
use Croon\Schema\PendingChangeKind;
use Croon\Schema\Schema;

/**
 * The migrations this installation has not finished, as `MigrationPlanner`
 * worked them out: those not run yet (`pending`, in file order), those an
 * unfinished apply already ran (`waiting` for the schema they lead to),
 * the steps of both as they run on the applied schema, and what keeps a
 * migration from running here (`problems`, by migration ID). `skipped` is
 * an installation that applied nothing yet: it has no content to migrate,
 * so its first apply records the pending migrations without running them.
 */
final readonly class MigrationPlan
{
    /**
     * @param  list<SchemaMigration>  $pending
     * @param  list<SchemaMigration>  $waiting
     * @param  list<PlannedStep>  $steps
     * @param  array<string, list<array<string, mixed>>>  $problems
     * @param  array<string, string>  $errors  files that do not read, by `migrations/{file}: {path}`
     * @param  list<string>  $targets  models the converted relations will point at
     */
    public function __construct(
        public array $pending = [],
        public array $waiting = [],
        public array $steps = [],
        public array $problems = [],
        public array $errors = [],
        public bool $skipped = false,
        public array $targets = [],
    ) {}

    /**
     * @return list<string>
     */
    public function pendingIds(): array
    {
        return array_map(static fn(SchemaMigration $migration): string => $migration->id, $this->pending);
    }

    /**
     * A digest of each pending migration's contents, by ID, so a job that
     * checked them can tell when a file changed afterwards.
     *
     * @return array<string, string>
     */
    public function digests(): array
    {
        $digests = [];

        foreach ($this->pending as $migration) {
            $digests[$migration->id] = hash('sha256', CanonicalJson::encode($migration));
        }

        return $digests;
    }

    /**
     * @return list<string>
     */
    public function waitingIds(): array
    {
        return array_map(static fn(SchemaMigration $migration): string => $migration->id, $this->waiting);
    }

    /**
     * The steps still to run, in order; only those that go through the
     * records of `$modelId` when given.
     *
     * @return list<PlannedStep>
     */
    public function pendingSteps(?string $modelId = null): array
    {
        return array_values(array_filter(
            $this->steps,
            static fn(PlannedStep $step): bool => $step->pending && ($modelId === null || in_array($modelId, $step->models, true)),
        ));
    }

    /**
     * Step `$index` of pending migration `$id`, as planned.
     */
    public function step(string $id, int $index): ?PlannedStep
    {
        foreach ($this->steps as $step) {
            if ($step->pending && $step->migration->id === $id && $step->index === $index) {
                return $step;
            }
        }

        return null;
    }

    /**
     * The migrations that cannot run here, each with its problems.
     *
     * @return list<array{id: string, file: string, description: string, problems: list<array<string, mixed>>}>
     */
    public function blocked(): array
    {
        $blocked = [];

        foreach ($this->unfinished() as $migration) {
            if (($this->problems[$migration->id] ?? []) !== []) {
                $blocked[] = ['id' => $migration->id, 'file' => $migration->file, 'description' => $migration->description, 'problems' => $this->problems[$migration->id]];
            }
        }

        return $blocked;
    }

    /**
     * The models whose records the planned steps of migration `$id`
     * change: what an apply that ran it keeps locked until it applies.
     *
     * @return list<string>
     */
    public function migrationModels(string $id): array
    {
        $models = [];

        foreach ($this->steps as $step) {
            if ($step->migration->id === $id) {
                $models = [...$models, ...$step->models];
            }
        }

        return array_values(array_unique($models));
    }

    /**
     * The models whose records the pending steps change.
     *
     * @return list<string>
     */
    public function models(): array
    {
        return array_values(array_unique(array_merge([], ...array_map(static fn(PlannedStep $step): array => $step->models, $this->pendingSteps()))));
    }

    /**
     * The changes, with each that needs a migration marked with the one
     * that covers it: a type change by a field conversion of that field, a
     * translation change by a translation step, and a removed model by a
     * step that deletes its records. A change of a model's kind is never
     * covered: no migration step makes one.
     *
     * @param  list<PendingChange>  $changes
     * @return list<PendingChange>
     */
    public function cover(array $changes): array
    {
        return array_map(function (PendingChange $change): PendingChange {
            if (! $change->needsMigration || $change->model === null) {
                return $change;
            }

            $kind = match (true) {
                $change->kind === PendingChangeKind::ModelRemoved => MigrationStepKind::DeleteModel,
                $change->kind === PendingChangeKind::FieldChanged && ($change->details[0]['property'] ?? null) === 'type' => MigrationStepKind::ConvertField,
                $change->kind === PendingChangeKind::FieldChanged && ($change->details[0]['property'] ?? null) === 'localized' => MigrationStepKind::TranslateField,
                default => null,
            };
            $covering = null;

            foreach ($this->steps as $planned) {
                $step = $planned->step;

                if ($step->kind === $kind && $step->modelId === $change->model->id && ($kind === MigrationStepKind::DeleteModel || $step->fieldId === $change->field?->id)) {
                    $covering = $planned->migration->id;
                }
            }

            return $covering === null ? $change : $change->coveredBy($covering);
        }, $changes);
    }

    /**
     * Every migration not finished, in file order, as `schema.changes`
     * lists them: `state` is `pending`, `waiting` (run by an apply that did
     * not finish), or `skipped` (an installation that applied nothing yet
     * records it without running it); each step names its model and field
     * as the files or the applied schema have them (its shape before and
     * after with the settings, which tell variants of a type apart), and, for a pending
     * migration, the records of its model (`records`, from `$records` by
     * model ID; null when not given): those it goes through or deletes.
     *
     * @param  array<string, int>  $records
     * @return list<array<string, mixed>>
     */
    public function summaries(Schema $files, array $records = []): array
    {
        $summaries = [];

        foreach ($this->unfinished() as $migration) {
            $waiting = in_array($migration, $this->waiting, true);
            $state = $waiting ? 'waiting' : ($this->skipped ? 'skipped' : 'pending');
            $summaries[] = [
                'id' => $migration->id,
                'file' => $migration->file,
                'description' => $migration->description,
                'createdAt' => $migration->createdAt,
                'fromHash' => $migration->fromHash,
                'toHash' => $migration->toHash,
                'state' => $state,
                'steps' => array_map(fn(MigrationStep $step, int $index): array => $this->summary($step, $files) + ['records' => $state === 'pending' ? $this->records($migration, $index, $records) : null], $migration->steps, array_keys($migration->steps)),
                'problems' => $this->problems[$migration->id] ?? [],
            ];
        }

        return $summaries;
    }

    /**
     * How many records step `$index` of `$migration` goes through or deletes, from `$records` by
     * model ID: those of its model, or of the models that hold the blocks
     * of a block model's field; null when they are not given.
     *
     * @param  array<string, int>  $records
     */
    private function records(SchemaMigration $migration, int $index, array $records): ?int
    {
        $models = [$migration->steps[$index]->modelId];

        foreach ($this->steps as $planned) {
            if ($planned->migration->id === $migration->id && $planned->index === $index) {
                $models = $planned->models;
            }
        }

        $counts = array_intersect_key($records, array_flip($models));

        return $counts === [] && $models !== [] ? null : array_sum($counts);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(MigrationStep $step, Schema $files): array
    {
        $from = $step->from();
        $to = $step->to();
        $model = $files->model($step->modelId);

        foreach ($this->steps as $planned) {
            if ($planned->step === $step) {
                $model = $planned->model;
            }
        }

        $text = static fn(array $data, string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';
        $shape = static fn(?array $field): ?array => $field === null ? null : ['type' => $text($field, 'type'), 'localized' => ($field['localized'] ?? false) === true, 'settings' => (object) (is_array($field['settings'] ?? null) ? $field['settings'] : [])];

        return [
            'kind' => $step->kind->value,
            'model' => $step->kind === MigrationStepKind::DeleteModel
                ? ['id' => $step->modelId, 'apiKey' => $text($from, 'apiKey'), 'label' => $text($from, 'label')]
                : ['id' => $step->modelId, 'apiKey' => $model->apiKey ?? '', 'label' => $model->label ?? ''],
            'field' => $step->fieldId === null ? null : ['id' => $step->fieldId, 'apiKey' => $text($from, 'apiKey'), 'label' => $text($from, 'label')],
            'from' => $step->kind === MigrationStepKind::DeleteModel ? null : $shape($from),
            'to' => $shape($to),
            'options' => (object) match ($step->kind) {
                MigrationStepKind::ConvertField => ['type' => $step->type(), 'settings' => (object) $step->settings()],
                MigrationStepKind::TranslateField => ['localized' => $step->localized(), 'fromLocale' => $step->fromLocale(), 'copyToAll' => $step->copyToAll()],
                MigrationStepKind::DeleteModel => [],
            },
        ];
    }

    /**
     * The waiting and pending migrations together, in file order.
     *
     * @return list<SchemaMigration>
     */
    private function unfinished(): array
    {
        $all = [...$this->waiting, ...$this->pending];
        usort($all, static fn(SchemaMigration $a, SchemaMigration $b): int => strcmp($a->file, $b->file));

        return $all;
    }
}
