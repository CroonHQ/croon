<?php

declare(strict_types=1);

namespace Croon\Content\Scheduling;

/**
 * What one run of the scheduler did: schedules carried out, failed, and
 * left for a later run.
 */
final readonly class ScheduleReport
{
    public function __construct(
        public int $done = 0,
        public int $failed = 0,
        public int $retry = 0,
    ) {}

    /**
     * @param  'done'|'failed'|'retry'  $outcome
     */
    public function with(string $outcome): self
    {
        return new self(
            $this->done + ($outcome === 'done' ? 1 : 0),
            $this->failed + ($outcome === 'failed' ? 1 : 0),
            $this->retry + ($outcome === 'retry' ? 1 : 0),
        );
    }

    /**
     * @return array{done: int, failed: int, retry: int}
     */
    public function toArray(): array
    {
        return ['done' => $this->done, 'failed' => $this->failed, 'retry' => $this->retry];
    }
}
