<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

/**
 * Validated input of the operations that name a package job (`id`).
 */
final readonly class PackageJobInput
{
    public function __construct(public string $id) {}
}
