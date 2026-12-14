<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Application;

/**
 * The version of the extension contract this Croon offers: its major
 * version, within which the contract only grows (see
 * https://croon.dev/docs/extensions). A Pro package names the one it was built for,
 * and the oldest Croon it runs on, as an extension may. Part of the
 * extension contract itself.
 */
final class Contract
{
    public static function version(): int
    {
        return self::of(Application::VERSION);
    }

    /**
     * This Croon's whole version, such as `1.2.0`.
     */
    public static function croonVersion(): string
    {
        return Application::VERSION;
    }

    /**
     * The contract version of a Croon version: its major version.
     */
    public static function of(string $croonVersion): int
    {
        return (int) explode('.', $croonVersion)[0];
    }
}
