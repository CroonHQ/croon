<?php

declare(strict_types=1);

namespace Croon\Extension;

use RuntimeException;

/**
 * Why the Pro package was not loaded, by a code the panel explains:
 * its manifest cannot be verified or read, it was built for another
 * contract or a newer Croon, a file is missing or not the one signed, or
 * it failed to register.
 */
final class ProRefused extends RuntimeException
{
    /**
     * @param  string|null  $version  Pro's version, when the manifest tells it
     */
    public function __construct(
        public readonly string $reason,
        public readonly ?string $version = null,
    ) {
        parent::__construct(sprintf('Croon Pro was not loaded: %s.', $reason));
    }
}
