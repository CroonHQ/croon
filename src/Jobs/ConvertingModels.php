<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Operations\OperationConflict;
use Croon\Schema\Migrations\MigrationLog;
use Croon\Schema\ModelLocks;

/**
 * Models whose records a job is rewriting: a field conversion (jobs in
 * `converting`; for a field of a block model, the models whose records hold
 * its blocks), a model deleted with its records, or an apply running
 * migrations. Their records cannot be written and their structure cannot
 * change until the job ends; neither can the models a converted relation
 * will point at, so the job can always be completed. A write to a model
 * whose conversion, or whose migrations, are being checked marks that
 * check stale, since it may no longer describe the records. Content
 * languages wait for conversions too, and outdate checks of translation
 * changes.
 *
 * An apply keeps the models its migrations rewrite in its data
 * (`migrationModels`, and `lockedModels` with the models their converted
 * relations will point at), from the start of its check. Once an apply
 * that ran migrations fails, their models stay write-locked
 * (`migration_waiting`) until an apply applies the schema they lead to:
 * their records are in the new shape, which the applied schema does not
 * describe yet.
 */
final readonly class ConvertingModels implements ModelLocks
{
    private const array KINDS = [FieldConversionJob::KIND, ModelDeletionJob::KIND, SchemaApplyJob::KIND];

    public function __construct(
        private JobRepository $jobs,
        private MigrationLog $migrations,
    ) {}

    /**
     * The field being converted in each model that has one. A field of a
     * block model is listed for the block, and again, with `blockId`, for
     * each model whose records hold the block, so their editors can say so.
     *
     * @return list<array{modelId: string, fieldId: string, blockId?: string}>
     */
    public function fields(): array
    {
        $fields = [];

        foreach ($this->jobs->inStates([JobState::Converting], FieldConversionJob::KIND) as $job) {
            $fieldId = is_string($job->input['fieldId'] ?? null) ? $job->input['fieldId'] : '';
            $fields[] = ['modelId' => $job->subject, 'fieldId' => $fieldId];

            foreach (array_diff(FieldConversionJob::models($job), [$job->subject]) as $model) {
                $fields[] = ['modelId' => $model, 'fieldId' => $fieldId, 'blockId' => $job->subject];
            }
        }

        return $fields;
    }

    /**
     * Called in the transaction of every write to a record of `$modelId`,
     * before it writes. The model's active job is locked first, so the write
     * and a confirmation of that job happen one after the other: a write
     * that comes first makes the check stale, one that comes after is refused.
     *
     * @throws OperationConflict `converting` while the model's records are being rewritten or deleted, `migration_waiting` while a migration that changed them waits for the apply that applies its schema
     */
    public function beforeWrite(string $modelId): void
    {
        $this->jobs->lockSubject($modelId);

        // A locking read: on MySQL a plain read could see the jobs as they were
        // before a confirmation that committed while this write waited.
        foreach ($this->jobs->inStates(JobState::active(), self::KINDS, lock: true) as $job) {
            if ($job->state === JobState::Converting && in_array($modelId, self::rewritten($job), true)) {
                throw new OperationConflict('converting');
            }

            if ($job->state !== JobState::Converting && in_array($modelId, self::locked($job), true)) {
                $this->jobs->markStale($job->id);
            }
        }

        if (in_array($modelId, $this->migrations->waitingModels(), true)) {
            throw new OperationConflict('migration_waiting');
        }
    }

    /**
     * Whether a field conversion or a model deletion that has not ended
     * goes through the records of any of `$models`. Another such job on
     * them waits for it: each writes the records it read, so one would
     * undo what the other wrote.
     *
     * @param  list<string>  $models
     */
    public function busy(array $models): bool
    {
        foreach ($this->jobs->inStates(JobState::active(), [FieldConversionJob::KIND, ModelDeletionJob::KIND]) as $job) {
            if (array_intersect(self::rewritten($job), $models) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Models whose records a migration waiting for an apply changed.
     *
     * @return list<string>
     */
    public function migrating(): array
    {
        return $this->migrations->waitingModels();
    }

    /**
     * Called in the transaction of a change of the content languages,
     * before it writes. Checks of turning translation on or off become
     * stale, since they planned with the languages of before.
     *
     * @throws OperationConflict `converting` while any field's values are being converted
     */
    public function beforeLocalesChange(): void
    {
        foreach ($this->jobs->inStates(JobState::active(), FieldConversionJob::KIND, lock: true) as $job) {
            if ($job->state === JobState::Converting) {
                throw new OperationConflict('converting');
            }

            if (is_bool($job->input['localized'] ?? null)) {
                $this->jobs->markStale($job->id);
            }
        }
    }

    public function lockedModels(): array
    {
        $locked = [];

        foreach ($this->jobs->inStates([JobState::Converting], self::KINDS) as $job) {
            $locked = [...$locked, ...self::locked($job)];
        }

        return array_values(array_unique($locked));
    }

    /**
     * Models whose records the job rewrites or deletes.
     *
     * @return list<string>
     */
    private static function rewritten(Job $job): array
    {
        return match ($job->kind) {
            SchemaApplyJob::KIND => self::listed($job->data['migrationModels'] ?? null),
            FieldConversionJob::KIND => FieldConversionJob::models($job),
            default => [$job->subject],
        };
    }

    /**
     * The model the job changes, those whose records it rewrites, the
     * block models through which those hold a converted block, and those
     * its converted relations will point at.
     *
     * @return list<string>
     */
    private static function locked(Job $job): array
    {
        if ($job->kind === SchemaApplyJob::KIND) {
            return self::listed($job->data['lockedModels'] ?? null);
        }

        $settings = $job->input['settings'] ?? null;

        return [$job->subject, ...self::rewritten($job), ...FieldConversionJob::blocks($job), ...self::listed(is_array($settings) ? $settings['models'] ?? null : null)];
    }

    /**
     * @return list<string>
     */
    private static function listed(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
