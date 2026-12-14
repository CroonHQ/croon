<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * A record's history (`id`): its revisions, newest first, `limit` (1–100,
 * default 50) at a time, after the revision `before` when given; `next` is
 * the cursor for the following page, null on the last. Each says what was
 * done (`action`), what made it (`origin`), the record's status and
 * languages then, who, and when, without the values (`records.revision`).
 * Anyone who reads the record's model reads its history.
 */
final readonly class ListRevisions extends RevisionOperation
{
    public function name(): string
    {
        return 'records.revisions';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            "Lists a record's revisions, newest first, without their values, with `next` as the cursor for the following page. Read one revision with `records.revision`.",
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'limit' => Shape::integer('How many revisions to return. 50 by default.', 1, 100)->optional(),
                'before' => Shape::uuid('ID of the revision the page starts after, as given in `next`.')->nullable()->optional(),
            ]),
        );
    }

    public function parse(array $input): RevisionsInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $limit = $reader->int('limit', default: 50, min: 1, max: 100);
        $before = $reader->uuid('before', required: false);
        $reader->validate();

        return new RevisionsInput((string) $id, $limit, $before);
    }

    protected function reachesForms(): bool
    {
        return true;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RevisionsInput);
        [$record] = $this->load($input->recordId, $context, ContentAction::Read);
        $revisions = $this->revisions->forRecord($record->id, $input->limit, $input->before);

        return [
            'revisions' => $this->summaries($revisions, $context),
            'next' => count($revisions) === $input->limit ? $revisions[count($revisions) - 1]->id : null,
        ];
    }
}
