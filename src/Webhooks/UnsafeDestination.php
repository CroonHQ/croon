<?php

declare(strict_types=1);

namespace Croon\Webhooks;

use RuntimeException;

/**
 * A webhook URL Croon will not call, with the reason as an error code:
 * `invalid`, `https_required`, `credentials`, `unresolvable`, or
 * `private_network`.
 */
final class UnsafeDestination extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct(sprintf('Unsafe webhook destination: %s.', $reason));
    }
}
