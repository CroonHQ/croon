<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Extension\Extension;
use Croon\Extension\Registry;
use Croon\Extension\TeamAccess;

/**
 * A package that lets several people sign in, as an activated Pro does,
 * or with `$allowed` false, as Pro on a host it does not cover, and that
 * registers Pro's operations on people and roles (`TeamOperation`).
 */
final readonly class TeamPackage implements Extension, TeamAccess
{
    public function __construct(private bool $allowed = true) {}

    public function register(Registry $registry): void
    {
        $registry->enableTeam($this);

        foreach (TeamOperation::all() as $operation) {
            $registry->addOperation($operation);
        }
    }

    public function allowed(): bool
    {
        return $this->allowed;
    }
}
