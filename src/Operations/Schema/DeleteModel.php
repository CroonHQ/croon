<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Closure;
use Croon\Content\RecordRepository;
use Croon\Jobs\ModelDeletionJob;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Migrations\MigrationStep;
use Croon\Schema\Migrations\MigrationWriter;
use Croon\Schema\Migrations\SchemaMigration;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaReader;
use Croon\Validation\ValidationFailed;

/**
 * Deletes a model that no other model refers to. A model with records is
 * refused (`has_records`) unless `deleteRecords` is true, with `confirm`
 * set to its API name, as typed by the person: then its records
 * are deleted first, batch by batch, by a job (`ModelDeletionJob`) that
 * removes the model at the end and writes the migration that deletes its
 * records on other installations; the answer is that `job`. A model
 * without records here is removed at once, and writes the same
 * migration: other installations may have records of it.
 */
final readonly class DeleteModel extends SchemaChange implements Destructive
{
    public function __construct(
        SchemaEditor $editor,
        SchemaReader $reader,
        private SchemaFiles $files,
        private RecordRepository $records,
        private ModelDeletionJob $deletion,
        private MigrationWriter $migrations,
    ) {
        parent::__construct($editor, $reader);
    }

    public function name(): string
    {
        return 'models.delete';
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a model that no other model refers to; refused with `has_records` when it has records unless `deleteRecords` is true with `confirm`, which starts a job that deletes them in batches and returns it.',
            Shape::object([
                'id' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'deleteRecords' => Shape::boolean('Deletes the records of the model first, by a job. False by default.')->optional(),
                'confirm' => Shape::string('API name of the model, typed out, required with `deleteRecords`.')->optional(),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof SchemaInput);
        $id = $input->id('id');
        $model = self::model($this->files->load(), $id);
        $records = ($input->data['deleteRecords'] ?? false) === true ? $this->records->countForModel($id) : 0;

        return sprintf(
            'delete the model “%s” (%s)%s',
            $model->label,
            $model->apiKey,
            $records === 0 ? '' : sprintf(' and its %d %s', $records, $records === 1 ? 'record' : 'records'),
        );
    }

    public function parse(array $input): SchemaInput
    {
        $parsed = SchemaInput::from($input, ['id' => SchemaInput::MODEL_ID]);
        $errors = [];

        foreach ($parsed->data as $key => $value) {
            if (! in_array($key, ['deleteRecords', 'confirm'], true)) {
                $errors[(string) $key] = 'unknown';
            } elseif ($key === 'deleteRecords' ? ! is_bool($value) : ! is_string($value)) {
                $errors[(string) $key] = 'invalid';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $parsed;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SchemaInput);
        $id = $input->id('id');

        if (($input->data['deleteRecords'] ?? false) === true) {
            $confirm = $input->data['confirm'] ?? null;

            return ['job' => $this->deletion->start($id, $context->actor, is_string($confirm) ? $confirm : null)->toArray()];
        }

        $types = $this->reader->types();
        $records = $this->records;

        $this->editor->change(static function (Schema $schema) use ($id, $types, $records): Schema {
            self::model($schema, $id);

            if ($schema->referencesTo($id, $types) !== []) {
                throw new ValidationFailed(['id' => 'in_use']);
            }

            if ($records->countForModel($id) > 0) {
                throw new ValidationFailed(['id' => 'has_records']);
            }

            return $schema->withoutModel($id);
        }, alongside: function (Schema $before, Schema $after) use ($id, $context): ?Closure {
            $model = $before->model($id);

            if ($model === null) {
                return null;
            }

            return $this->migrations->write(
                SchemaMigration::create(
                    $this->migrations->newId(),
                    sprintf('Delete the model %s (%s) and its records', $model->label, $model->apiKey),
                    $before->hash(),
                    $after->hash(),
                    [MigrationStep::deleteModel($model)],
                ),
                null,
                ['type' => $context->actor->type->value, 'id' => $context->actor->id, 'name' => $context->actor->name],
                [['kind' => 'deleteModel', 'deleted' => 0]],
            );
        });

        return ['deleted' => $id];
    }
}
