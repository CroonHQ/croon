<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

/**
 * Validated input of `updates.start`: the version the person chose, and
 * whether they accept that the loaded Pro waits for its next release.
 */
final readonly class StartUpdateInput
{
    public function __construct(
        public string $version,
        public bool $acceptPro = false,
    ) {}
}
