<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * Validated input of `records.scheduled`: a page of schedules.
 */
final readonly class ScheduledRecordsInput
{
    public function __construct(
        public int $limit,
        public int $offset,
    ) {}
}
