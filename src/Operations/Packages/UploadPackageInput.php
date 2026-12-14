<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

/**
 * Validated input of `packages.upload`: the uploaded archive.
 */
final readonly class UploadPackageInput
{
    public function __construct(public string $upload) {}
}
