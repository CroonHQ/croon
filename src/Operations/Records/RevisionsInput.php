<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of `records.revisions`: the record, how many revisions,
 * and the revision the page starts after, if any.
 */
final readonly class RevisionsInput
{
    public function __construct(
        public string $recordId,
        public int $limit,
        public ?string $before,
    ) {}
}
