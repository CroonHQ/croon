<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Extension\Extension;
use Croon\Extension\Registry;
use Croon\Extension\RoleLanguages;

/**
 * A package that registers a check of a role's languages, as Pro does:
 * it lets roles be limited to any languages, or with `$refusal`, refuses
 * every new list with that code.
 */
final readonly class RoleLanguagesPackage implements Extension, RoleLanguages
{
    public function __construct(private ?string $refusal = null) {}

    public function register(Registry $registry): void
    {
        $registry->addRoleLanguages($this);
    }

    public function check(array $locales, array $projectLocales): ?string
    {
        return $this->refusal;
    }
}
