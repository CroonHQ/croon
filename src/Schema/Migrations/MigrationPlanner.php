<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Croon\Schema\Conversions\ConversionPlan;
use Croon\Schema\Conversions\ConversionPlanner;
use Croon\Schema\Conversions\RecordModels;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Validation\ValidationFailed;

/**
 * Works out how the migrations this installation has not finished would
 * run on it (see `MigrationPlan`), and whether they can.
 *
 * Each step's source is checked against the applied schema as the steps
 * before it leave it, never against a whole-schema hash: a field step
 * expects its field to be what it was where the migration was written
 * (`from`). Safe changes made before or after it in development (a
 * label, a validation, another model) change the hash but not what the
 * step does, so they must not stop it. A field is compared by what
 * decides the shape of its stored values: its type, whether it is
 * translated, and the settings its type fixes (a long text's format). A
 * step whose model or field this installation never applied (one created
 * and then changed or deleted before it travelled here) has nothing
 * stored to migrate: it is left out, and its migration runs without it.
 * A step's target settings are checked against the files, since they may
 * name a model or field the same files add.
 *
 * Then, the steps must lead to the files: each field a step converts ends
 * as the files have it, and each model a step deletes is gone from them.
 * Otherwise applying the files after the migrations would leave values in
 * a shape their field does not read. Problems, by code:
 * `field_differs` (with `expected` and `found`),
 * `step_invalid` (the conversion cannot be made here, with `errors`),
 * `files_differ` (with `expected` and `found`, null when the files no
 * longer have the field), `files_model_present`, and `baseline_unknown`
 * when what was applied is not known, so nothing can be checked.
 *
 * Migrations are planned in file order, which is the order they run in.
 * Those an unfinished apply already ran (`waiting`) are replayed in their
 * place without checks: their records are converted already, and the
 * steps after them build on what they left.
 */
final readonly class MigrationPlanner
{
    public function __construct(
        private MigrationFiles $files,
        private MigrationLog $log,
        private ConversionPlanner $planner,
        private FieldTypes $types,
        private RecordModels $records,
    ) {}

    /**
     * @param  Schema|null  $applied  the applied schema; null when it is not known
     * @param  bool  $fresh  whether the installation applied nothing yet
     * @param  array<string, string>|null  $texts  the migration files that come with `$files`, by path, when they are not this installation's
     */
    public function plan(?Schema $applied, Schema $files, bool $fresh, ?array $texts = null): MigrationPlan
    {
        $read = $texts === null ? $this->files->read() : MigrationFiles::parse($texts);
        $recorded = $this->log->all();
        $pending = [];
        $waiting = [];

        foreach ($read['migrations'] as $migration) {
            if (! array_key_exists($migration->id, $recorded)) {
                $pending[] = $migration;
            } elseif (! $recorded[$migration->id]) {
                $waiting[] = $migration;
            }
        }

        if ($read['errors'] !== []) {
            return new MigrationPlan($pending, $waiting, errors: $read['errors']);
        }

        if ($fresh) {
            return new MigrationPlan($pending, skipped: true);
        }

        if ($applied === null) {
            $problems = [];

            foreach ([...$waiting, ...$pending] as $migration) {
                $problems[$migration->id] = [['step' => null, 'code' => 'baseline_unknown']];
            }

            return new MigrationPlan($pending, $waiting, problems: $problems);
        }

        $schema = $applied;
        $steps = [];
        $problems = [];
        $targets = [];

        foreach ($read['migrations'] as $migration) {
            $checked = in_array($migration, $pending, true);

            if (! $checked && ! in_array($migration, $waiting, true)) {
                continue;
            }

            foreach ($migration->steps as $index => $step) {
                [$planned, $problem] = $this->planStep($schema, $migration, $index, $step, $checked, $files);

                if ($problem !== null) {
                    $problems[$migration->id][] = ['step' => $index] + $problem;
                }

                if ($planned === null) {
                    continue;
                }

                $steps[] = $planned;
                $schema = $planned->plan === null ? $schema->withoutModel($step->modelId) : $schema->withModel($planned->plan->model);

                if ($checked && $planned->plan !== null) {
                    $to = $planned->plan->to;
                    $targets = [...$targets, ...$this->types->find($to->type)?->referencedModels($to->settings) ?? []];
                }
            }
        }

        foreach ($this->filesProblems($steps, $schema, $files) as $id => $found) {
            foreach ($found as $problem) {
                $problems[$id][] = $problem;
            }
        }

        return new MigrationPlan($pending, $waiting, $steps, $problems, targets: array_values(array_unique($targets)));
    }

    /**
     * A step as it runs on `$schema`, or the problem that keeps it from
     * running. Unchecked steps (already run) are planned when they can be,
     * and otherwise left out.
     *
     * @return array{0: PlannedStep|null, 1: array<string, mixed>|null}
     */
    private function planStep(Schema $schema, SchemaMigration $migration, int $index, MigrationStep $step, bool $checked, Schema $files): array
    {
        $model = $schema->model($step->modelId);

        // Never applied here (made and changed or deleted before it travelled): nothing stored to migrate.
        if ($model === null) {
            return [null, null];
        }

        if ($step->kind === MigrationStepKind::DeleteModel) {
            return [new PlannedStep($migration, $index, $step, $schema, $model, null, $checked, [$model->id]), null];
        }

        $field = $model->field((string) $step->fieldId);

        if ($field === null) {
            return [null, null];
        }

        $expected = $this->shape($step->from());
        $found = $this->shape(self::plain($field));

        if ($expected !== $found) {
            return self::refused(['code' => 'field_differs', 'expected' => $expected, 'found' => $found], $checked);
        }

        // A block model's field has its values in the records of the models that hold its blocks.
        $models = $model->kind === ModelKind::Block ? $schema->modelsHolding($model->id, $this->types) : [$model->id];

        try {
            return [new PlannedStep($migration, $index, $step, $schema, $model, $this->conversion($schema, $model, $step, $files), $checked, $models), null];
        } catch (ValidationFailed $exception) {
            return self::refused(['code' => 'step_invalid', 'errors' => (object) $exception->errors], $checked);
        }
    }

    /**
     * A step that cannot be planned: with its problem when it is checked.
     *
     * @param  array<string, mixed>  $problem
     * @return array{0: null, 1: array<string, mixed>|null}
     */
    private static function refused(array $problem, bool $checked): array
    {
        return [null, $checked ? $problem : null];
    }

    /**
     * @throws ValidationFailed when the conversion cannot be made on `$schema`
     */
    private function conversion(Schema $schema, Model $model, MigrationStep $step, Schema $files): ConversionPlan
    {
        $field = $model->field((string) $step->fieldId) ?? throw new ValidationFailed(['fieldId' => 'invalid']);

        return $step->kind === MigrationStepKind::TranslateField
            ? $this->planner->planTranslation($schema, $model, $field, $step->localized(), $step->fromLocale(), $step->copyToAll())
            : $this->planner->plan($schema, $model, $field, $step->type(), $step->settings(), $this->records, $files);
    }

    /**
     * Where the steps do not lead to the files: each field converted must
     * end as the files have it, each model deleted must be gone from them.
     * A problem goes to the last migration that touches the field or model.
     *
     * @param  list<PlannedStep>  $steps
     * @return array<string, list<array<string, mixed>>>
     */
    private function filesProblems(array $steps, Schema $after, Schema $files): array
    {
        $last = [];

        foreach ($steps as $planned) {
            $last[$planned->step->modelId . '/' . ($planned->step->fieldId ?? '')] = $planned;
        }

        $problems = [];

        foreach ($last as $planned) {
            $step = $planned->step;

            if ($step->kind === MigrationStepKind::DeleteModel) {
                if ($files->model($step->modelId) !== null) {
                    $problems[$planned->migration->id][] = ['step' => $planned->index, 'code' => 'files_model_present'];
                }

                continue;
            }

            $ended = $after->model($step->modelId)?->field((string) $step->fieldId);

            // A model a later step deleted takes the field with it.
            if ($ended === null) {
                continue;
            }

            $wanted = $files->model($step->modelId)?->field((string) $step->fieldId);
            $expected = $this->shape(self::plain($ended));
            $found = $wanted === null ? null : $this->shape(self::plain($wanted));

            if ($expected !== $found) {
                $problems[$planned->migration->id][] = ['step' => $planned->index, 'code' => 'files_differ', 'expected' => $expected, 'found' => $found];
            }
        }

        return $problems;
    }

    /**
     * What decides the shape of a field's stored values: its type,
     * whether it is translated, and the settings its type fixes.
     *
     * @param  array<string, mixed>  $field
     * @return array{type: string, localized: bool, settings: array<string, mixed>}
     */
    private function shape(array $field): array
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : '';
        $settings = is_array($field['settings'] ?? null) ? $field['settings'] : [];
        $fixed = [];

        foreach ($this->types->find($type)?->fixedSettings() ?? [] as $name) {
            $fixed[$name] = $settings[$name] ?? null;
        }

        return ['type' => $type, 'localized' => ($field['localized'] ?? false) === true, 'settings' => $fixed];
    }

    /**
     * @return array<string, mixed>
     */
    private static function plain(object $value): array
    {
        $decoded = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? array_filter($decoded, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
