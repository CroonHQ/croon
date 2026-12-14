<?php

declare(strict_types=1);

namespace Croon\Packages;

use RuntimeException;

/**
 * A package this installation will not read or import: damaged, of
 * another format, from a newer Croon, needing what this server lacks, or
 * opened with a wrong password. `reason` is a stable code clients
 * translate (`package_invalid`, `package_damaged`, `package_newer`,
 * `requirements`, `package_password`, ...), kept as the job's error; `details` says more, such as the requirements missing.
 */
final class PackageRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $reason,
        public readonly array $details = [],
    ) {
        parent::__construct(sprintf('The package was refused: %s.', $reason));
    }
}
