<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Content\FieldValues;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * The records that link to a record (`id`) through relation fields, link
 * fields, or links inside other fields, theirs or inside their blocks, in
 * their draft or published version: at most 50, most recently changed
 * first, each without its values but with its title and model, and how many there are in all (`total`). Found through the
 * value index, which holds each linked record's ID under the field of the
 * record that links to it. Only records of models the actor reads are
 * listed and counted.
 */
final readonly class ListRecordLinks extends RecordOperation
{
    /** Records listed at most; `total` counts them all. */
    public const int LIMIT = 50;

    public function name(): string
    {
        return 'records.links';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the records that link to a record through relation fields, link fields, or links inside fields, at most 50, most recently changed first, with the total. Only models the actor reads are included.',
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
            ]),
        );
    }

    public function parse(array $input): RecordIdInput
    {
        return self::recordId($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordIdInput);
        [$record, $model, $schema] = $this->load($input->id, $context, ContentAction::Read);
        $fieldIds = (new FieldValues($this->types))->linkingFields($schema, [$model->id], $context->actor->access->scope);
        ['records' => $linking, 'total' => $total] = $this->records->linking($record->id, $fieldIds, self::LIMIT);
        $links = [];

        foreach ($linking as $link) {
            $source = $schema->model($link->modelId);

            if ($source !== null) {
                $links[] = $this->presenter->listed($link, $source, $schema);
            }
        }

        return ['links' => $links, 'total' => $total];
    }
}
