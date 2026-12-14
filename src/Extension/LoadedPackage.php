<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * A package Croon loads besides the core, with the name its field types
 * are shown as coming from: `pro` for Croon Pro, an extension's own name
 * (`acme`). Croon names it as it loads it; a package never declares
 * where it comes from, so it cannot pass for another.
 */
final readonly class LoadedPackage
{
    public const string PRO = 'pro';

    public function __construct(
        public string $origin,
        public Extension $extension,
    ) {}
}
