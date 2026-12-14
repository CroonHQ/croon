<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

/**
 * Validated input of the operations that name a package (`file`).
 */
final readonly class PackageFileInput
{
    public function __construct(public string $file) {}
}
