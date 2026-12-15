<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Closure;
use Croon\Auth\Actor;
use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Conversions\ConversionPlan;
use Croon\Schema\Conversions\ConversionPlanner;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Migrations\MigrationStep;
use Croon\Schema\Migrations\MigrationWriter;
use Croon\Schema\Migrations\SchemaMigration;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaState;
use Croon\Validation\ValidationFailed;

/**
 * Converts a field to another type in two passes over the model's records,
 * in record ID order. A field of a block model has its values in the
 * blocks that records of other models hold: its passes go through the
 * records of each of those models (`Schema::modelsHolding()`) in turn,
 * found again before each batch, so a model that starts holding the block
 * meanwhile is gone through too, and `report.models` names them (see
 * `ConvertingModels`). The check (`checking`) only reads: it counts the
 * records whose values are kept, changed, or cleared, with samples, the
 * records whose converted values would clash in a unique field, and those
 * whose converted values break a validation the field keeps, with the
 * values before and after of the first records it rewrites or clears
 * (`examples`, shown only to who may read the model: `JobView`). Once
 * confirmed (`converting`), each batch rewrites the field's values in both
 * versions of its records and reindexes them, in the transaction that saves
 * the checkpoint, so a failed batch runs again from where it started. The
 * batch that finds no records left applies the schema change through the
 * schema editor, never one that rewrote records, so a schema change that
 * cannot be made never undoes converted values. A field that changed
 * outside the editor while it was converted (its file edited by hand) ends
 * the job `failed`, at whichever batch finds it, which unlocks the model;
 * values converted so far stay.
 *
 * Completing writes the change's migration (`schema/migrations/`), which
 * other installations run before applying the files that carry the change,
 * and records it as run here (see `MigrationWriter`).
 *
 * Conversions work on the files, which they rewrite records against, so
 * none starts while the files hold changes not applied yet
 * (`changes_pending`): they would convert against a schema Croon does not
 * run on.
 *
 * Writes to the records it goes through mark a check stale (see
 * `ConvertingModels`), and confirming a stale check is refused: from the
 * confirmation on, writes wait, so what was checked is what is converted.
 * A conversion does not start while another, or a model deletion, goes
 * through any of the same records (`conversion_active`).
 *
 * Turning translation on or off for a field with records runs the same way
 * (`startTranslation`): its input holds `localized` (with `fromLocale` or
 * `copyToAll`) instead of `type` and `settings`, and the report counts the
 * records that keep their value, lose other languages (changed), or have
 * none in the chosen language (cleared, which includes records not written
 * in it). Records keep their languages either way.
 */
final readonly class FieldConversionJob implements JobHandler
{
    public const string KIND = 'fields.convert';

    public function __construct(
        private SchemaFiles $files,
        private SchemaState $state,
        private SchemaEditor $editor,
        private ConversionPlanner $planner,
        private RecordRepository $records,
        private JobRepository $jobs,
        private RecordConversion $conversion,
        private MigrationWriter $migrations,
        private ConvertingModels $converting,
        private FieldTypes $types,
    ) {}

    public function kind(): string
    {
        return self::KIND;
    }

    /**
     * Starts the check of converting field `$fieldId` of model `$modelId` to
     * `$type` with `$settings`.
     *
     * @throws OperationDenied `schema_locked`
     * @throws ResourceNotFound
     * @throws ValidationFailed when the conversion is not offered or its settings are invalid
     * @throws OperationConflict `changes_pending` while the files hold changes not applied, `conversion_active` while another job works on the model or its records
     */
    public function start(string $modelId, string $fieldId, string $type, mixed $settings, string $actorId): Job
    {
        [$schema, $model, $field] = $this->subject($modelId, $fieldId);
        $plan = $this->planner->plan($schema, $model, $field, $type, $settings, $this->records);

        return $this->begin($schema, $plan, ['type' => $type, 'settings' => $plan->to->settings], $actorId);
    }

    /**
     * Starts the check of turning translation of field `$fieldId` of model
     * `$modelId` on or off: off keeps the value of `$fromLocale` (by
     * default the primary language), on stores the shared value in the
     * primary language, or in every language with `$copyToAll`.
     *
     * @throws OperationDenied `schema_locked`
     * @throws ResourceNotFound
     * @throws ValidationFailed when the field already is as asked, a language is unknown, or the change would break a condition
     * @throws OperationConflict `changes_pending` while the files hold changes not applied, `conversion_active` while another job works on the model or its records
     */
    public function startTranslation(string $modelId, string $fieldId, bool $localized, ?string $fromLocale, bool $copyToAll, string $actorId): Job
    {
        [$schema, $model, $field] = $this->subject($modelId, $fieldId);
        $plan = $this->planner->planTranslation($schema, $model, $field, $localized, $fromLocale, $copyToAll);
        $change = $localized ? ['localized' => true, 'copyToAll' => $copyToAll] : ['localized' => false, 'fromLocale' => $plan->translation?->fromLocale];

        return $this->begin($schema, $plan, $change, $actorId);
    }

    public function run(Job $job, BatchLimits $limits): Job
    {
        if (! $job->state->runs()) {
            return $job;
        }

        $converting = $job->state === JobState::Converting;

        try {
            $schema = $this->files->load();
        } catch (SchemaInvalid) {
            // The models it goes through are read from the files: it waits until they are valid again.
            return $job->withError('schema_invalid');
        }
        $models = $this->modelsThrough($schema, $job->subject);
        [$model, $batch, $done] = $this->nextBatch($job, $models, $limits);

        if ($batch === [] && $converting) {
            return $this->complete($job);
        }

        try {
            $plan = $this->plan($job, $schema);
        } catch (OperationConflict $exception) {
            // A converting field changed outside the editor: the conversion cannot go on.
            if ($converting) {
                return $job->withState(JobState::Failed)->withError($exception->reason);
            }

            throw $exception;
        }
        $report = $job->report;
        $checkpoint = $model === self::current($job, $models) ? $job->checkpoint : null;
        $after = $schema->withModel($plan->model);
        $processed = 0;

        foreach ($batch as $record) {
            if (! $limits->allows($processed)) {
                break;
            }

            [$draft, $published] = $this->conversion->convert($record, $schema, $plan);

            if ($converting) {
                $this->conversion->rewrite($record, $after, $plan, $draft, $published);
            } else {
                $report = $this->conversion->check($job->id, '', $plan, $report, [], $record->id, $draft, $published);
                $report = RecordConversion::example($report, [], $record, $draft, $published);
            }

            $outcome = RecordConversion::worst($draft, $published);

            if ($converting && $outcome !== null) {
                $report = JobReport::increment($report, ['converted', $outcome->value]);
            }

            $checkpoint = $record->id;
            $processed++;
        }

        // A model that started holding the block meanwhile adds its records to the total.
        $total = $job->total + $this->count(array_values(array_diff($models, self::models($job))));
        $report['models'] = $models;
        $report['blocks'] = $this->blocksThrough($schema, $job->subject);
        $job = $job->advanced($checkpoint, $job->processed + $processed, $total, $report, ['model' => $model, 'done' => $done] + $job->data);

        // The next batch finds no records and completes a conversion; one that ended a model moves on to the next.
        if ($converting || $processed < count($batch) || count($batch) === $limits->records || array_diff($models, [...$done, $model]) !== []) {
            return $job;
        }

        return $job->advanced($checkpoint, $job->processed, $job->processed, $report, [])->withState(JobState::Checked);
    }

    /**
     * IDs of the models whose records a conversion goes through: the
     * converted field's own, or for a field of a block model those that
     * may hold its blocks, as the job last found them (`report.models`);
     * the job's model for a job that has not found them.
     *
     * @return list<string>
     */
    public static function models(Job $job): array
    {
        $models = $job->report['models'] ?? null;

        return is_array($models) ? array_values(array_filter($models, is_string(...))) : [$job->subject];
    }

    /**
     * IDs of the block models that hold a converted block model's blocks
     * on the way to the models it goes through, as the job last found them
     * (`report.blocks`); none for other conversions.
     *
     * @return list<string>
     */
    public static function blocks(Job $job): array
    {
        $blocks = $job->report['blocks'] ?? null;

        return is_array($blocks) ? array_values(array_filter($blocks, is_string(...))) : [];
    }

    public function confirm(Job $job, array $options, Actor $actor): Job
    {
        if ($options !== []) {
            throw new ValidationFailed(array_fill_keys(array_map(strval(...), array_keys($options)), 'unknown'));
        }

        $this->editor->assertOpen();

        if ($job->stale) {
            throw new OperationConflict('stale_check');
        }

        if (JobReport::count($job->report, ['uniqueConflicts']) > 0) {
            throw new OperationConflict('has_duplicates');
        }

        $files = $this->files->load();
        $plan = $this->plan($job, $files);
        $models = $this->modelsThrough($files, $job->subject);
        $total = $this->count($models);
        $report = ['converted' => ['kept' => 0, 'changed' => 0, 'cleared' => 0], 'models' => $models, 'blocks' => $this->blocksThrough($files, $job->subject)] + $job->report;

        return $job->withState(JobState::Converting, $total)->advanced(null, 0, $total, $report, [
            'to' => $plan->to->toArray(),
            'actor' => ['type' => $actor->type->value, 'id' => $actor->id, 'name' => $actor->name],
            'migration' => $this->migrations->newId(),
            'fromHash' => $files->hash(),
        ]);
    }

    /**
     * The schema, model, and field a new conversion works on.
     *
     * @return array{0: Schema, 1: Model, 2: Field}
     *
     * @throws OperationDenied `schema_locked`
     * @throws ResourceNotFound
     * @throws OperationConflict `changes_pending` while the files hold changes not applied
     */
    private function subject(string $modelId, string $fieldId): array
    {
        $this->editor->assertOpen();
        $schema = $this->files->load();

        if (! $this->state->inSync($schema)) {
            throw new OperationConflict('changes_pending');
        }

        $model = $schema->model($modelId) ?? throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $modelId));
        $field = $model->field($fieldId) ?? throw new ResourceNotFound(sprintf('Field "%s" does not exist.', $fieldId));

        return [$schema, $model, $field];
    }

    /**
     * Creates the job of a planned conversion, with `$change` (what the
     * field becomes) in its input, ready to check.
     *
     * @param  array<string, mixed>  $change
     *
     * @throws OperationConflict `conversion_active` while another job works on the model or its records
     */
    private function begin(Schema $schema, ConversionPlan $plan, array $change, string $actorId): Job
    {
        $models = $this->modelsThrough($schema, $plan->model->id);

        if ($this->converting->busy($models)) {
            throw new OperationConflict('conversion_active');
        }

        $total = $this->count($models);
        $job = $this->jobs->create(
            self::KIND,
            $plan->model->id,
            JobState::Checking,
            ['modelId' => $plan->model->id, 'fieldId' => $plan->from->id, ...$change, 'from' => $plan->from->toArray()],
            $total,
            $actorId,
            [...RecordConversion::emptyCheck(), 'schema' => $plan->adjustments, 'models' => $models, 'blocks' => $this->blocksThrough($schema, $plan->model->id)],
        );

        return $job ?? throw new OperationConflict('conversion_active');
    }

    /**
     * IDs of the models whose records converting a field of `$modelId`
     * goes through under `$schema`: the model itself, or for a block
     * model the models that may hold its blocks.
     *
     * @return list<string>
     */
    private function modelsThrough(Schema $schema, string $modelId): array
    {
        return $schema->model($modelId)?->kind === ModelKind::Block ? $schema->modelsHolding($modelId, $this->types) : [$modelId];
    }

    /**
     * IDs of the block models between a converted block model `$modelId`
     * and the models of `modelsThrough()`: their structure decides which
     * records hold its blocks. None for a model that is not a block.
     *
     * @return list<string>
     */
    private function blocksThrough(Schema $schema, string $modelId): array
    {
        return $schema->model($modelId)?->kind === ModelKind::Block ? $schema->blocksHolding($modelId, $this->types) : [];
    }

    /**
     * The next records a pass goes through: those after the checkpoint in
     * the model it is on, or else the first of the next of `$models` it has
     * not finished. Models found empty are added to those finished, and a
     * model is left only once it has none left.
     *
     * @param  list<string>  $models
     * @return array{0: string|null, 1: list<Record>, 2: list<string>} the model, its records, and the models finished
     */
    private function nextBatch(Job $job, array $models, BatchLimits $limits): array
    {
        $done = $job->data['done'] ?? null;
        $done = is_array($done) ? array_values(array_filter($done, is_string(...))) : [];
        $current = self::current($job, $models);
        // The model the checkpoint is in comes first, so a model that starts holding the block meanwhile waits its turn.
        $order = $current !== null && in_array($current, $models, true) ? [$current, ...array_diff($models, [$current])] : $models;

        foreach (array_diff($order, $done) as $model) {
            $batch = $this->records->batch($model, $model === $current ? $job->checkpoint : null, $limits->records);

            if ($batch !== []) {
                return [$model, $batch, $done];
            }

            $done[] = $model;
        }

        return [null, [], $done];
    }

    /**
     * The model the job's checkpoint is in: the first it goes through
     * until a batch names one.
     *
     * @param  list<string>  $models
     */
    private static function current(Job $job, array $models): ?string
    {
        return is_string($job->data['model'] ?? null) ? $job->data['model'] : $models[0] ?? null;
    }

    /**
     * How many records the models have in all.
     *
     * @param  list<string>  $models
     */
    private function count(array $models): int
    {
        return array_sum(array_map(fn(string $model): int => $this->records->countForModel($model), $models));
    }

    /**
     * The conversion as planned now, for a field still defined as it was
     * when the job started.
     *
     * @throws OperationConflict `schema_changed` when the field or what it refers to changed
     */
    private function plan(Job $job, Schema $schema): ConversionPlan
    {
        $model = $schema->model($job->subject);
        $field = $model?->field(self::fieldId($job));

        if ($model === null || $field === null || ! self::matches($field, $job->input['from'] ?? null)) {
            throw new OperationConflict('schema_changed');
        }

        $input = $job->input;

        try {
            return is_bool($input['localized'] ?? null)
                ? $this->planner->planTranslation($schema, $model, $field, $input['localized'], is_string($input['fromLocale'] ?? null) ? $input['fromLocale'] : null, ($input['copyToAll'] ?? false) === true)
                : $this->planner->plan($schema, $model, $field, is_string($input['type'] ?? null) ? $input['type'] : '', $input['settings'] ?? [], $this->records);
        } catch (ValidationFailed) {
            throw new OperationConflict('schema_changed');
        }
    }

    /**
     * Applies the schema change once every record is converted, and writes
     * its migration (see `MigrationWriter`) under the same lock, so the
     * files that carry the change carry what it did to stored values. A
     * field already defined as the target was converted by an earlier
     * attempt whose files were written: the job just ends, writing the
     * migration if that attempt did not. A schema change that cannot be
     * made now (schema editing locked, invalid files) leaves the job
     * converting with the reason as its error, and the next run tries
     * again. Any other reason (the field was changed or removed by hand,
     * the change is no longer valid) ends the job `failed`, which unlocks
     * the model: values converted so far stay, and each record is checked
     * against its field on its next save.
     */
    private function complete(Job $job): Job
    {
        try {
            $this->editor->change(function (Schema $schema) use ($job): Schema {
                $field = $schema->model($job->subject)?->field(self::fieldId($job));

                if ($field !== null && self::matches($field, $job->data['to'] ?? null)) {
                    return $schema;
                }

                return $schema->withModel($this->plan($job, $schema)->model);
            }, $job->subject, fn(Schema $before, Schema $after): ?Closure => $this->writeMigration($job, $before, $after));
        } catch (OperationDenied $exception) {
            return $job->withError($exception->reason);
        } catch (SchemaInvalid) {
            return $job->withError('schema_invalid');
        } catch (OperationConflict $exception) {
            return $job->withState(JobState::Failed)->withError($exception->reason);
        } catch (ValidationFailed) {
            return $job->withState(JobState::Failed)->withError('invalid_schema_change');
        }

        return $job->advanced($job->checkpoint, $job->processed, $job->processed, $job->report, [])->withState(JobState::Done);
    }

    /**
     * Writes the migration of a completed conversion: one `convertField`
     * or `translateField` step, from the field as the job started to the
     * field as the files now have it. On a completion that runs again after
     * the files were written, the schema did not change, so the migration
     * keeps the hash the files had when the conversion was confirmed.
     * Returns what removes the file it wrote.
     */
    private function writeMigration(Job $job, Schema $before, Schema $after): ?Closure
    {
        $model = $after->model($job->subject);
        $to = $model?->field(self::fieldId($job));
        $from = $job->input['from'] ?? null;

        if ($model === null || $to === null || ! is_array($from)) {
            return null;
        }

        $from = array_filter($from, is_string(...), ARRAY_FILTER_USE_KEY);
        $fromType = is_string($from['type'] ?? null) ? $from['type'] : '';
        $input = $job->input;
        $translation = is_bool($input['localized'] ?? null);
        $fromLocale = is_string($input['fromLocale'] ?? null) ? $input['fromLocale'] : null;
        $step = $translation
            ? MigrationStep::translateField($model->id, $from, $to, $fromLocale, ($input['copyToAll'] ?? false) === true)
            : MigrationStep::convertField($model->id, $from, $to, is_string($input['type'] ?? null) ? $input['type'] : $to->type, $to->settings);
        $description = $translation
            ? sprintf('Turn translation %s for %s › %s', $to->localized ? 'on' : 'off', $model->label, $to->label)
            : sprintf('Convert %s › %s from %s to %s', $model->label, $to->label, $fromType, $to->type);
        $id = is_string($job->data['migration'] ?? null) ? $job->data['migration'] : $this->migrations->newId();
        $actor = self::actor($job);
        $converted = is_array($job->report['converted'] ?? null) ? $job->report['converted'] : [];

        $confirmed = is_string($job->data['fromHash'] ?? null) ? $job->data['fromHash'] : null;
        $fromHash = $before->hash() === $after->hash() ? $confirmed : $before->hash();

        return $this->migrations->write(
            SchemaMigration::create($id, $description, $fromHash, $after->hash(), [$step]),
            $job->id,
            $actor,
            [['kind' => $step->kind->value, 'converted' => (object) $converted]],
        );
    }

    /**
     * Who confirmed the conversion, as the operation log names them; the
     * actor who started it, unnamed, for a job confirmed before that was kept.
     *
     * @return array{type: string, id: string, name: string}
     */
    private static function actor(Job $job): array
    {
        $actor = $job->data['actor'] ?? null;

        return is_array($actor) && is_string($actor['type'] ?? null) && is_string($actor['id'] ?? null) && is_string($actor['name'] ?? null)
            ? ['type' => $actor['type'], 'id' => $actor['id'], 'name' => $actor['name']]
            : ['type' => 'user', 'id' => $job->createdBy, 'name' => ''];
    }

    private static function fieldId(Job $job): string
    {
        return is_string($job->input['fieldId'] ?? null) ? $job->input['fieldId'] : '';
    }

    /**
     * Whether the field is defined as `$definition` (a field in file shape).
     */
    private static function matches(Field $field, mixed $definition): bool
    {
        return CanonicalJson::encode($field->toArray()) === CanonicalJson::encode($definition);
    }
}
