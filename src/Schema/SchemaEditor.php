<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Config\SchemaEditing;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Validation\ValidationFailed;
use Throwable;

/**
 * Applies one structural change: loads the files, lets the change build the
 * next schema, checks it as a whole, writes the files, and records the new
 * schema as applied (its hash and the snapshot of its files). Installations
 * whose schema editing is locked refuse every change until it is opened
 * again in config.php.
 *
 * While the files hold changes the database has not applied (after a pull
 * or an upload, a fresh installation's uploaded models included), every
 * edit is refused (`changes_pending`): the panel edits the applied schema
 * it shows, and writing a form built from it over the files would undo
 * the changes waiting there. They are applied first (`applyPending()`).
 * The one exception completes a field conversion that was running when the
 * files changed: its records are already converted, so the change is
 * written to the files and made to the applied schema too, which is
 * recorded when it fits, leaving the outside changes pending.
 *
 * Applying the pending changes (`applyPending()`) records the files as
 * applied without changing them, under the same lock, on locked
 * installations too: it is how they change.
 *
 * Models that `ModelLocks` names (while their values are converted) refuse
 * every change but the one that completes their conversion. The observer,
 * if any, hears of each change written (webhooks for `schema.changed`).
 */
final readonly class SchemaEditor
{
    public function __construct(
        private SchemaFiles $files,
        private SchemaState $state,
        private SchemaEditing $editing,
        private SchemaLock $lock,
        private ?ModelLocks $locks = null,
        private ?SchemaObserver $observer = null,
    ) {}

    /**
     * @throws OperationDenied when schema editing is locked
     */
    public function assertOpen(): void
    {
        if ($this->editing === SchemaEditing::Locked) {
            throw new OperationDenied('schema_locked');
        }
    }

    /**
     * @param  callable(Schema): Schema  $change
     * @param  string|null  $completing  the model whose conversion this change completes; it may change while locked
     * @param  (callable(Schema, Schema): ((callable(): void)|null))|null  $alongside  writes what goes with the change (its migration), under the lock and before the files, with the schema before and after; what it returns undoes that when writing the files fails, so a change is never written without it
     *
     * @throws OperationDenied when schema editing is locked
     * @throws OperationConflict `changes_pending` while the files hold changes not applied, `converting` when the change touches a locked model
     * @throws ValidationFailed when the change would make the schema invalid
     * @throws SchemaInvalid when the files on disk are already invalid
     */
    public function change(callable $change, ?string $completing = null, ?callable $alongside = null): Schema
    {
        $this->assertOpen();

        return $this->lock->hold(function () use ($change, $completing, $alongside): Schema {
            $before = $this->files->load();
            $wasInSync = $this->state->inSync($before);

            if (! $wasInSync && $completing === null) {
                throw new OperationConflict('changes_pending');
            }

            $after = $change($before);

            foreach ($this->locks?->lockedModels() ?? [] as $locked) {
                if ($locked !== $completing && CanonicalJson::encode($before->model($locked)) !== CanonicalJson::encode($after->model($locked))) {
                    throw new OperationConflict('converting');
                }
            }

            // The files were valid before, so only the change can have broken a reference.
            $broken = $this->files->brokenReferences($after);

            if ($broken !== []) {
                throw new ValidationFailed(array_fill_keys(array_column($broken, 'key'), 'invalid_reference'));
            }

            $problems = self::kindErrors($before, $this->files->kindProblems($after));

            if ($problems !== []) {
                throw new ValidationFailed($problems);
            }

            $options = self::optionErrors($before, [...$this->files->conditionProblems($after), ...$after->generationProblems()]);

            if ($options !== []) {
                throw new ValidationFailed($options);
            }

            $undo = $alongside === null ? null : $alongside($before, $after);

            try {
                $this->files->save($before, $after);
            } catch (Throwable $exception) {
                if ($undo !== null) {
                    $undo();
                }

                throw $exception;
            }

            if ($wasInSync) {
                $this->state->markApplied($after);
            } else {
                $this->applyToApplied($change);
            }

            $this->observer?->schemaChanged($after);

            return $after;
        });
    }

    /**
     * Records the files as the applied schema, when their hash is still
     * `$hash` (the one reviewed), and tells the observer. `$applying` runs
     * first, under the lock, with the schema applied until now (null when
     * it is not known: an installation from before snapshots whose files
     * changed), the files, and the hash applied until now, so what applying
     * does besides (a history entry) is written in the same transaction.
     *
     * @param  callable(Schema|null, Schema, string|null): void  $applying
     *
     * @throws OperationConflict `files_changed` when the files are no longer the ones reviewed
     * @throws SchemaInvalid when the files are invalid
     */
    public function applyPending(string $hash, callable $applying): Schema
    {
        return $this->lock->hold(function () use ($hash, $applying): Schema {
            $files = $this->files->load();

            if ($files->hash() !== $hash) {
                throw new OperationConflict('files_changed');
            }

            $from = $this->state->appliedHash();
            $applying($from === null ? new Schema(locales: $files->locales) : $this->files->applied($this->state), $files, $from);
            $this->state->markApplied($files);
            $this->observer?->schemaChanged($files);

            return $files;
        });
    }

    /**
     * Makes the change that completes a conversion to the applied schema
     * too and records the result, when the applied schema is known and the
     * change fits it as it fits the files.
     *
     * @param  callable(Schema): Schema  $change
     */
    private function applyToApplied(callable $change): void
    {
        $applied = $this->files->applied($this->state);

        if ($applied === null || $this->state->appliedHash() !== $applied->hash()) {
            return;
        }

        try {
            $next = $change($applied);
        } catch (ValidationFailed|ResourceNotFound) {
            return;
        }

        if ($this->files->brokenReferences($next) !== [] || $this->files->kindProblems($next) !== [] || $this->files->conditionProblems($next) !== [] || $next->generationProblems() !== []) {
            return;
        }

        $this->state->markApplied($next);
    }

    /**
     * Errors for the problems with blocks or forms that a change makes. A problem
     * of a field the change touched is keyed as the operation's input is
     * (`settings`); one of another field it made deeper is keyed by that
     * field (`models.row.fields.columns.settings`), and also reported on
     * the change itself, which caused it.
     *
     * @param  list<array{model: Model, index: int, key: string, code: string}>  $problems
     * @return array<string, string>
     */
    private static function kindErrors(Schema $before, array $problems): array
    {
        $errors = [];

        foreach ($problems as ['model' => $model, 'index' => $index, 'key' => $key, 'code' => $code]) {
            $field = $model->fields[$index] ?? null;
            $previous = $field === null ? null : $before->model($model->id)?->field($field->id);

            if ($field !== null && $previous !== null && CanonicalJson::encode($previous) === CanonicalJson::encode($field)) {
                $errors["models.{$model->apiKey}.fields.{$field->apiKey}.{$key}"] = $code;
            }

            $errors[$key] ??= $code;
        }

        return $errors;
    }

    /**
     * Errors for the conditions and generations a change breaks. One of a
     * field the change touched is keyed as the operation's input is
     * (`condition.field`, `generation.fields.0`),
     * and one of a group whose condition it set by the group's place in
     * the layout (`layout.0.condition.field`). One that broke because
     * something else changed, such as the options of the field it names,
     * is keyed by the model and its target
     * (`models.post.fields.summary.condition.values.0`,
     * `models.post.layout.0.condition`).
     *
     * @param  list<array{model: Model, target: Field|Section, path: string, key: string, code: string}>  $problems
     * @return array<string, string>
     */
    private static function optionErrors(Schema $before, array $problems): array
    {
        $errors = [];

        foreach ($problems as ['model' => $model, 'target' => $target, 'path' => $path, 'key' => $key, 'code' => $code]) {
            $previous = $before->model($model->id);

            if ($target instanceof Field) {
                $old = $previous?->field($target->id);
                $errors[$old !== null && CanonicalJson::encode($old) === CanonicalJson::encode($target) ? "models.{$model->apiKey}.fields.{$target->apiKey}.{$key}" : $key] = $code;

                continue;
            }

            $old = array_values(array_filter($previous?->layout->groups() ?? [], static fn(Section $group): bool => $group->id === $target->id))[0] ?? null;
            $kept = $old !== null && CanonicalJson::encode($old->condition) === CanonicalJson::encode($target->condition);
            $errors[$kept ? "models.{$model->apiKey}.{$path}.{$key}" : "{$path}.{$key}"] = $code;
        }

        return $errors;
    }
}
