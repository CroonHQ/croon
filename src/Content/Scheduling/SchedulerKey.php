<?php

declare(strict_types=1);

namespace Croon\Content\Scheduling;

/**
 * The key in the scheduler's address (`/api/scheduler/{key}`), which a
 * host's cron or an uptime monitor calls so schedules run on time. It is
 * derived from the installation's secret in `config.php`, so it is never
 * stored, exported, or carried by a package, and only admins see it; a new
 * secret makes a new key.
 */
final class SchedulerKey
{
    public const string PATTERN = '[0-9a-f]{40}';

    public static function of(string $secret): string
    {
        return substr(hash_hmac('sha256', 'croon.scheduler', $secret), 0, 40);
    }

    public static function matches(string $secret, string $key): bool
    {
        return hash_equals(self::of($secret), $key);
    }
}
