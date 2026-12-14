<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of `records.pending`: a page (`limit` 0 asks only for
 * the counts) and an optional model to list alone.
 */
final readonly class PendingRecordsInput
{
    public function __construct(
        public int $limit,
        public int $offset,
        public ?string $modelId = null,
    ) {}
}
