<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Counts attempts by key in a window, as sign-ins are, so a public
 * endpoint can limit what one address sends. Keys are the package's own
 * (such as a form and an address) and never meet the core's. Part of the
 * extension contract (see https://croon.dev/docs/extensions).
 */
interface PublicThrottle
{
    /**
     * Seconds to wait before the next attempt under `$key`, or null when
     * fewer than `$max` were counted in the last `$windowSeconds` (a day
     * at most), whose window starts with the first attempt counted.
     */
    public function retryAfter(string $key, int $max, int $windowSeconds): ?int;

    /**
     * Counts an attempt under `$key`.
     */
    public function hit(string $key): void;

    /**
     * Counts an attempt under `$key` and answers the seconds to wait when
     * it is one more than `$max` in the last `$windowSeconds` (from a
     * second to a day), or null when it may go on. Use it, and not
     * `retryAfter()` then `hit()`, to limit what is sent: attempts made
     * at the same moment are each counted before any is answered.
     */
    public function attempt(string $key, int $max, int $windowSeconds): ?int;
}
