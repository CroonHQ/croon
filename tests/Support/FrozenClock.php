<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Support\Clock;
use DateInterval;
use DateTimeImmutable;

/**
 * A clock that only moves when a test moves it.
 */
final class FrozenClock implements Clock
{
    public function __construct(private DateTimeImmutable $now = new DateTimeImmutable('2026-11-14 12:00:00 UTC')) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->add(new DateInterval($interval));
    }
}
