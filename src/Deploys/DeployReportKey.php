<?php

declare(strict_types=1);

namespace Croon\Deploys;

/**
 * The key in a deploy's report address (`/api/deploys/{id}/reports/{key}`),
 * which the site's build calls to say how it went. Like the scheduler's
 * key, it is derived from the installation's secret in `config.php`, and
 * from the deploy's ID, so it is never stored, exported, or carried by a
 * package, only admins see it, and a new secret makes a new key.
 */
final class DeployReportKey
{
    public const string PATTERN = '[0-9a-f]{40}';

    public static function of(string $secret, string $deployId): string
    {
        return substr(hash_hmac('sha256', 'croon.deploy-report.' . $deployId, $secret), 0, 40);
    }

    public static function matches(string $secret, string $deployId, string $key): bool
    {
        return hash_equals(self::of($secret, $deployId), $key);
    }

    /**
     * The address, from the installation's root.
     */
    public static function path(string $secret, string $deployId): string
    {
        return '/api/deploys/' . $deployId . '/reports/' . self::of($secret, $deployId);
    }
}
