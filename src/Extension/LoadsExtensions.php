<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * What Pro's entry class implements to bring the extensions of an
 * installation (`extensions/<name>/`): it finds and loads them, and Croon
 * registers each one after Pro, leaving out one that fails as it registers
 * so that Pro and the others keep working. Part of the extension contract
 * (see https://croon.dev/docs/extensions).
 */
interface LoadsExtensions
{
    /**
     * Every extension found, in the order they register: each one loaded,
     * or the reason it was left out. Called once per request, before
     * anything registers.
     *
     * @return list<InstalledExtension>
     */
    public function extensions(): array;
}
