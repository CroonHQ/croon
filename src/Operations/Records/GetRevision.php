<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Content\RecordLocales;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * One revision (`id`) to read: what `records.revisions` lists of it, its
 * record (`recordId`), and the draft it kept, by API name in the form
 * `records.get` answers drafts (`values`), with its languages resolved as
 * the project has them now. Fields the model no longer has are left out.
 * Anyone who reads the record's model reads it.
 */
final readonly class GetRevision extends RevisionOperation
{
    public function name(): string
    {
        return 'records.revision';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            "Returns one revision of a record's history with the draft it kept, by field API name. Takes the ID of a revision, as `records.revisions` lists them.",
            Shape::object([
                'id' => Shape::uuid('ID of the revision.'),
            ]),
        );
    }

    public function parse(array $input): RecordIdInput
    {
        return self::recordId($input);
    }

    protected function reachesForms(): bool
    {
        return true;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordIdInput);
        [$revision, $record, $model, $schema] = $this->loadRevision($input->id, $context, ContentAction::Read);
        $summary = $this->summaries([$revision], $context)[0];

        return [
            'revision' => [
                ...$summary,
                'recordId' => $record->id,
                'locales' => RecordLocales::resolve($revision->draftLocales, $schema),
                'values' => $this->presenter->forEditor($revision->asDraftOf($record), $model, $schema)['draft'],
            ],
        ];
    }
}
