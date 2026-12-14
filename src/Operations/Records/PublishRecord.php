<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Publishes the draft of a record (`id`) with its languages, once every
 * required field has a value, a translated one in every public language
 * of the record. Hidden languages are being prepared, so they may still be
 * empty, and languages the record is not written in are not asked for.
 * Drafts saved incomplete must be finished, and a model that needs every
 * language refuses a record without each public one (`locales.{code}`).
 * Publishing takes the whole record live, in every language, so it needs
 * the publish action on the model, whatever languages the actor edits.
 */
final readonly class PublishRecord extends RecordOperation
{
    protected const array AGENT_DEFAULTS = ['response' => RecordResponse::Summary->value];

    public function name(): string
    {
        return 'records.publish';
    }

    public function describe(): Description
    {
        return new Description(
            'Publishes the draft of a record with its languages once every required field has a value; otherwise it refuses and lists what is missing. Needs the publish action on the model.',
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

        return $this->respond($this->publishDraft($record, $model, $schema, $context), $model, $schema, $context, $input->response);
    }
}
