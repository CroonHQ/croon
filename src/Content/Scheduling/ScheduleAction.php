<?php

declare(strict_types=1);

namespace Croon\Content\Scheduling;

/**
 * What a schedule does to its record when it is due, and the admin API
 * operation that does it, the same one an editor runs.
 */
enum ScheduleAction: string
{
    case Publish = 'publish';
    case Unpublish = 'unpublish';

    public function operation(): string
    {
        return "records.{$this->value}";
    }
}
