<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of operations on several records at once: their IDs,
 * each once, in the order sent.
 */
final readonly class RecordIdsInput
{
    /**
     * @param  non-empty-list<string>  $ids
     */
    public function __construct(public array $ids) {}
}
