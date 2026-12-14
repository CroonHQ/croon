<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of `records.move`.
 */
final readonly class MoveRecordInput
{
    /**
     * @param  string|null  $after  the record it goes right after, or null for the first place
     */
    public function __construct(
        public string $id,
        public ?string $after,
    ) {}
}
