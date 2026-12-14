<?php

declare(strict_types=1);

namespace Croon\Update;

use RuntimeException;
use Throwable;

/**
 * A step of checking for, downloading, or installing a release that could
 * not be done: an unreachable feed, a signature that does not verify, a
 * full disk. `reason` is a stable code that clients translate (such as
 * `signature_invalid` or `download_failed`); a job keeps it as its error.
 */
final class UpdateFailed extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
