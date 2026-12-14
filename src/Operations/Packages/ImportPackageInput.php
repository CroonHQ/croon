<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Packages\PackagePart;
use SensitiveParameter;

/**
 * Validated input of `packages.import`: the inspected job, the parts to
 * take (empty for all), the package's password, the project's name typed
 * in production, and whether to import a package taken before again.
 */
final readonly class ImportPackageInput
{
    /**
     * @param  list<PackagePart>  $parts
     */
    public function __construct(
        public string $id,
        public array $parts,
        #[SensitiveParameter]
        public ?string $password,
        public ?string $confirmation,
        public bool $reimport,
    ) {}
}
