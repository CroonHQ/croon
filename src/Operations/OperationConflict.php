<?php

declare(strict_types=1);

namespace Croon\Operations;

use RuntimeException;

/**
 * The operation cannot run in the current state of the installation, such
 * as editing a record while its model is being converted. `reason` is a
 * stable code that clients translate; the API answers 409. `details` adds
 * what a client needs to resolve it, such as the asset an upload
 * duplicates, as extra members of the problem response.
 */
final class OperationConflict extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $reason,
        public readonly array $details = [],
    ) {
        parent::__construct(sprintf('Operation conflicts with the current state: %s.', $reason));
    }
}
