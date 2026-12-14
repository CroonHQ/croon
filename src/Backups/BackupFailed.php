<?php

declare(strict_types=1);

namespace Croon\Backups;

use RuntimeException;
use Throwable;

/**
 * A backup step the server could not do, such as writing to a full disk or
 * reading a damaged archive. `reason` is a stable code that clients
 * translate (`write_failed`, `database_copy_failed`, `unreadable`,
 * `backup_newer`); the job keeps it as its error, so the step can be tried
 * again.
 */
final class BackupFailed extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
