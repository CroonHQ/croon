<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Jobs\Job;

/**
 * Input of `backups.run` once prepared: when it started (`hrtime`),
 * whether it was a restore's turn to exchange the installation for the
 * backup, and the job as that left it, or null when another request was at
 * it.
 */
final readonly class RunBackupInput
{
    public function __construct(
        public string $id,
        public int|float $startedAt,
        public bool $swapping,
        public ?Job $swapped,
    ) {}
}
