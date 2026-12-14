<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Content\RecordTitle;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Deletes a record (`id`) and both its versions. Relations that pointed at it
 * are left as they are; the Content API skips records that no longer exist.
 * It is refused while someone else holds the record, and with `version`,
 * when the draft changed since it was read (see
 * `RecordOperation::assertCurrent()`).
 */
final readonly class DeleteRecord extends RecordOperation implements Destructive
{
    public function name(): string
    {
        return 'records.delete';
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a record with both its versions. Relations that pointed at it are left as they are.',
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'version' => Shape::integer('Optional: `meta.version` of the record as it was read, to refuse deleting it (`changed`) when its draft changed since.', 1)->optional(),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof RecordIdInput);
        $schema = $this->schema->load();
        [$record, $model] = $this->load($input->id, $context, ContentAction::Delete, $schema);
        $title = RecordTitle::of($record, $model, $schema);

        return $title === '' ? sprintf('delete an untitled record (%s)', $model->label) : sprintf('delete the record “%s” (%s)', $title, $model->label);
    }

    public function parse(array $input): RecordIdInput
    {
        return self::recordId($input, version: false);
    }

    protected function reachesForms(): bool
    {
        return true;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordIdInput);
        [$record, $model] = $this->load($input->id, $context, ContentAction::Delete);
        $this->assertCurrent($record, $input->version, $context);
        $this->records->delete($record, $model);

        return ['deleted' => $record->id];
    }
}
