<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Takes a record (`id`) off the site; its draft stays. Like publishing,
 * it needs the publish action on the model.
 */
final readonly class UnpublishRecord extends RecordOperation
{
    protected const array AGENT_DEFAULTS = ['response' => RecordResponse::Summary->value];

    public function name(): string
    {
        return 'records.unpublish';
    }

    public function describe(): Description
    {
        return new Description(
            'Takes a record off the site; its draft stays. Needs the publish action on the model.',
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'response' => self::responseShape(),
            ]),
        );
    }

    public function parse(array $input): RecordIdInput
    {
        return self::recordId($input, response: true);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordIdInput);
        [$record, $model, $schema] = $this->load($input->id, $context, ContentAction::Publish);
        $draft = $this->records->unpublish($record, $model, $schema, $context->actor->id);

        return $this->respond($draft, $model, $schema, $context, $input->response);
    }
}
