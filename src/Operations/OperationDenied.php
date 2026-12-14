<?php

declare(strict_types=1);

namespace Croon\Operations;

use RuntimeException;

/**
 * The actor may not run the operation. `reason` is a stable code that clients
 * translate: `forbidden`, `read_only`, or one an operation defines.
 */
final class OperationDenied extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct(sprintf('Operation denied: %s.', $reason));
    }
}
