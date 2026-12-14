<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Signs texts with the installation's secret, so a link the package made
 * (a private file's, for a few minutes) cannot be made or changed by
 * anyone else. Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface Signer
{
    /**
     * A signature of `$payload` that `verify()` accepts for `$ttlSeconds`;
     * the time it ends is part of it.
     */
    public function sign(string $payload, int $ttlSeconds): string;

    /**
     * Whether `$signature` was made by `sign()` for `$payload` on this
     * installation and has not expired.
     */
    public function verify(string $payload, string $signature): bool;
}
