<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Closure;
use Croon\Auth\Actor;
use Croon\Content\RecordRepository;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Migrations\MigrationStep;
use Croon\Schema\Migrations\MigrationWriter;
use Croon\Schema\Migrations\SchemaMigration;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaState;
use Croon\Validation\ValidationFailed;

/**
 * Deletes a model with its records (`models.delete` with `deleteRecords`):
 * a model can hold more records than one request deletes, so it is a job
 * that deletes them batch by batch, as `records.delete` deletes each
 * (`RecordDeletion`). The request is the confirmation (the panel asks to
 * type the model's API name first), so the job starts `converting`; from
 * then on the model's records cannot be written and its structure cannot
 * change (see `ConvertingModels`). The batch that finds no records left
 * removes the model through the schema editor and writes the migration
 * that deletes its records elsewhere (`deleteModel`), recorded as run here.
 *
 * Like conversions, it starts only while schema editing is open and the
 * files hold no changes not applied, never while other models refer to
 * it (`in_use`), and never while a conversion goes through its records
 * (`conversion_active`). A model removed or referred to from its file by hand
 * meanwhile ends the job `failed`; records deleted so far stay deleted.
 */
final readonly class ModelDeletionJob implements JobHandler
{
    public const string KIND = 'models.delete';

    public function __construct(
        private SchemaFiles $files,
        private SchemaState $state,
        private SchemaEditor $editor,
        private RecordRepository $records,
        private RecordDeletion $deletion,
        private JobRepository $jobs,
        private FieldTypes $types,
        private MigrationWriter $migrations,
        private ConvertingModels $converting,
    ) {}

    public function kind(): string
    {
        return self::KIND;
    }

    /**
     * Starts deleting model `$modelId` with its records, for `$actor`, who
     * confirmed it by typing its API name (`$confirm`): deleting content
     * is never one stray request away.
     *
     * @throws OperationDenied `schema_locked`
     * @throws ResourceNotFound
     * @throws ValidationFailed `confirm: required` or `mismatch`, `id: in_use` while other models refer to it
     * @throws OperationConflict `changes_pending` while the files hold changes not applied, `conversion_active` while another job works on the model or its records
     * @throws SchemaInvalid when the files are invalid
     */
    public function start(string $modelId, Actor $actor, ?string $confirm): Job
    {
        $this->editor->assertOpen();
        $schema = $this->files->load();

        if (! $this->state->inSync($schema)) {
            throw new OperationConflict('changes_pending');
        }

        $model = $schema->model($modelId) ?? throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $modelId));

        if ($confirm !== $model->apiKey) {
            throw new ValidationFailed(['confirm' => $confirm === null ? 'required' : 'mismatch']);
        }

        if ($schema->referencesTo($modelId, $this->types) !== []) {
            throw new ValidationFailed(['id' => 'in_use']);
        }

        if ($this->converting->busy([$modelId])) {
            throw new OperationConflict('conversion_active');
        }

        $total = $this->records->countForModel($modelId);
        $job = $this->jobs->create(self::KIND, $modelId, JobState::Converting, ['modelId' => $modelId, 'deleteRecords' => true], $total, $actor->id, ['model' => ['id' => $model->id, 'apiKey' => $model->apiKey, 'label' => $model->label], 'deleted' => 0])
            ?? throw new OperationConflict('conversion_active');

        return $this->jobs->save($job->advanced(null, 0, $total, $job->report, [
            'actor' => ['type' => $actor->type->value, 'id' => $actor->id, 'name' => $actor->name],
            'migration' => $this->migrations->newId(),
        ]));
    }

    public function run(Job $job, BatchLimits $limits): Job
    {
        if ($job->state !== JobState::Converting) {
            return $job;
        }

        try {
            $model = $this->files->load()->model($job->subject);
        } catch (SchemaInvalid) {
            return $job->withError('schema_invalid');
        }

        // Removed from its file by hand: the model is gone, and so is what to delete.
        if ($model === null) {
            return $job->withState(JobState::Failed)->withError('schema_changed');
        }

        $deleted = $this->deletion->next($model, $limits);

        if ($deleted === 0) {
            return $this->complete($job, $model);
        }

        $processed = $job->processed + $deleted;

        return $job->advanced(null, $processed, max($job->total, $processed), ['deleted' => $processed] + $job->report, $job->data);
    }

    /**
     * It never waits for confirmation: the request to delete was it.
     */
    public function confirm(Job $job, array $options, Actor $actor): Job
    {
        throw new OperationConflict('not_checked');
    }

    /**
     * Removes the model once its records are gone, and writes the
     * migration under the same lock. A change that cannot be made now
     * (schema editing locked, invalid files) leaves the job running with
     * the reason as its error, and the next run tries again; one that is
     * no longer valid (a model refers to it now) ends it `failed`.
     */
    private function complete(Job $job, Model $model): Job
    {
        try {
            $this->editor->change(function (Schema $schema) use ($job): Schema {
                if ($schema->referencesTo($job->subject, $this->types) !== []) {
                    throw new ValidationFailed(['id' => 'in_use']);
                }

                return $schema->withoutModel($job->subject);
            }, $job->subject, fn(Schema $before, Schema $after): Closure => $this->migrations->write(
                SchemaMigration::create(
                    is_string($job->data['migration'] ?? null) ? $job->data['migration'] : $this->migrations->newId(),
                    sprintf('Delete the model %s (%s) and its records', $model->label, $model->apiKey),
                    $before->hash(),
                    $after->hash(),
                    [MigrationStep::deleteModel($model)],
                ),
                $job->id,
                self::actor($job),
                [['kind' => 'deleteModel', 'deleted' => $job->processed]],
            ));
        } catch (OperationDenied $exception) {
            return $job->withError($exception->reason);
        } catch (SchemaInvalid) {
            return $job->withError('schema_invalid');
        } catch (OperationConflict $exception) {
            return $job->withState(JobState::Failed)->withError($exception->reason);
        } catch (ValidationFailed) {
            return $job->withState(JobState::Failed)->withError('in_use');
        }

        return $job->advanced(null, $job->processed, $job->processed, $job->report, $job->data)->withState(JobState::Done);
    }

    /**
     * @return array{type: string, id: string, name: string}
     */
    private static function actor(Job $job): array
    {
        $actor = $job->data['actor'] ?? null;

        return is_array($actor) && is_string($actor['type'] ?? null) && is_string($actor['id'] ?? null) && is_string($actor['name'] ?? null)
            ? ['type' => $actor['type'], 'id' => $actor['id'], 'name' => $actor['name']]
            : ['type' => 'user', 'id' => $job->createdBy, 'name' => ''];
    }
}
