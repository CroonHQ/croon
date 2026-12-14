<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Content\Scheduling\ScheduleAction;

/**
 * Validated input of `records.unschedule`: the record, and the action to
 * cancel, or null for both.
 */
final readonly class UnscheduleRecordInput
{
    public function __construct(
        public string $id,
        public ?ScheduleAction $action,
    ) {}
}
