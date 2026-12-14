<?php

declare(strict_types=1);

namespace Croon\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The real time, always in UTC: stored dates never depend on server settings.
 */
final readonly class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
