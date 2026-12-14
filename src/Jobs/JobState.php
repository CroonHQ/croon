<?php

declare(strict_types=1);

namespace Croon\Jobs;

/**
 * Where a job stands. A job first checks what it would do (`checking`, then
 * `checked`), waits for confirmation, does it (`converting`), and ends
 * `done`. Before it starts changing data it can be `cancelled`; a job whose
 * last step became impossible ends `failed`.
 */
enum JobState: string
{
    case Checking = 'checking';
    case Checked = 'checked';
    case Converting = 'converting';
    case Done = 'done';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    /** @return list<self> */
    public static function active(): array
    {
        return [self::Checking, self::Checked, self::Converting];
    }

    /**
     * Whether the job has not ended: it runs, or waits for confirmation.
     */
    public function isActive(): bool
    {
        return in_array($this, self::active(), true);
    }

    /**
     * Whether `jobs.run` has batches left to process in this state.
     */
    public function runs(): bool
    {
        return $this === self::Checking || $this === self::Converting;
    }
}
