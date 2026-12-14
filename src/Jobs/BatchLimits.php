<?php

declare(strict_types=1);

namespace Croon\Jobs;

/**
 * How much one batch of a job may do: at most `records` items or `seconds`
 * of work, whichever comes first, so a batch ends well within the 30
 * seconds shared hosts commonly allow a request.
 */
final readonly class BatchLimits
{
    public const int RECORDS = 200;

    public const float SECONDS = 5.0;

    private float $startedAt;

    public function __construct(
        public int $records = self::RECORDS,
        public float $seconds = self::SECONDS,
    ) {
        $this->startedAt = microtime(true);
    }

    /**
     * Whether the batch may process another item after `$processed` ones.
     * The first one is always allowed, so every batch advances.
     */
    public function allows(int $processed): bool
    {
        return $processed === 0 || ($processed < $this->records && microtime(true) - $this->startedAt < $this->seconds);
    }
}
