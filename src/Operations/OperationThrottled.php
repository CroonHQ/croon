<?php

declare(strict_types=1);

namespace Croon\Operations;

use RuntimeException;

/**
 * Too many recent failures, such as wrong current passwords: the actor
 * waits `retryAfter` seconds before trying again. The API answers 429.
 */
final class OperationThrottled extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(sprintf('Operation throttled for %d seconds.', $retryAfter));
    }
}
