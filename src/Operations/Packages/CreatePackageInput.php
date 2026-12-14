<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Packages\PackageOptions;
use SensitiveParameter;

/**
 * Validated input of `packages.create`: what the package holds, the
 * password of a complete package, and the release it carries, once
 * `CreatePackage::prepare()` chose it.
 */
final readonly class CreatePackageInput
{
    public function __construct(
        public PackageOptions $options,
        #[SensitiveParameter]
        public ?string $password,
        /** @var array{version: string, manifestUrl: string, archiveUrl: string}|null */
        public ?array $release = null,
    ) {}
}
