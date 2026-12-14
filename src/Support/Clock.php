<?php

declare(strict_types=1);

namespace Croon\Support;

use DateTimeImmutable;

/**
 * Source of the current time, so expiry rules can be tested with a fixed one.
 */
interface Clock
{
    public function now(): DateTimeImmutable;
}
