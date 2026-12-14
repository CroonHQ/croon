<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Auth\Actor;
use Croon\Database\Connection;
use Croon\Extension\PublicRecords;
use Croon\Extension\SubmissionRefused;
use Croon\Jobs\ConvertingModels;
use Croon\Operations\OperationConflict;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Validation\ValidationFailed;
use LogicException;

/**
 * Creates the records of forms: what a site's visitors send, through a
 * package's public endpoint. Values are checked as `records.create` checks
 * an editor's, and required fields too, since a submission is never
 * finished later; the record is created by the system actor, and record
 * observers hear of it in the same transaction, so webhooks that ask for
 * `record.created` are called.
 */
final readonly class Submissions implements PublicRecords
{
    public function __construct(
        private LiveSchema $schema,
        private RecordRepository $records,
        private RecordValues $values,
        private UniqueValues $unique,
        private ConvertingModels $converting,
        private Connection $connection,
    ) {}

    public function submit(Model $form, array $values): string
    {
        return $this->connection->transaction(function () use ($form, $values): string {
            [$model, $schema] = $this->current($form);

            try {
                $this->converting->beforeWrite($model->id);
            } catch (OperationConflict) {
                throw new SubmissionRefused(['form' => 'converting']);
            }

            try {
                $stored = $this->checked($model, $schema, $values);
            } catch (ValidationFailed $exception) {
                throw new SubmissionRefused($exception->errors);
            }

            return $this->records->create($model, $schema, $stored, null, Actor::SYSTEM_ID)->id;
        });
    }

    public function validate(Model $form, array $values): array
    {
        [$model, $schema] = $this->current($form);

        try {
            $this->checked($model, $schema, $values);
        } catch (ValidationFailed $exception) {
            return $exception->errors;
        }

        return [];
    }

    /**
     * The form as the schema has it now, with the schema.
     *
     * @return array{0: Model, 1: Schema}
     *
     * @throws LogicException for a model that is no form, which a submission never names
     * @throws SubmissionRefused `form: missing` when the schema no longer has it as a form
     */
    private function current(Model $form): array
    {
        if (! $form->kind->holdsSubmissions()) {
            throw new LogicException(sprintf('Model "%s" is no form: only forms take submissions.', $form->apiKey));
        }

        $schema = $this->schema->load();
        $model = $schema->model($form->id);

        // The model may have changed since the caller read it; it must still be a form.
        if ($model === null || ! $model->kind->holdsSubmissions()) {
            throw new SubmissionRefused(['form' => 'missing']);
        }

        return [$model, $schema];
    }

    /**
     * The stored values of a new record of `$model` with `$input`: its
     * defaults with the input applied, every required field filled, and
     * unique values unused.
     *
     * @param  array<mixed>  $input  values by API name
     * @return array<string, mixed>
     *
     * @throws ValidationFailed keyed by API name
     */
    private function checked(Model $model, Schema $schema, array $input): array
    {
        $locales = RecordLocales::codes(null, $schema);
        $values = $this->values->apply($model, $schema, $locales, $input, $this->values->defaults($model, $locales[0]));
        $errors = $this->values->missingRequired($model, $schema, $schema->publicLocaleCodes(), $values)
            + $this->unique->clashes($model, $values, null);

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $values;
    }
}
