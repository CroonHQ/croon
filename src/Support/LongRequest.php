<?php

declare(strict_types=1);

namespace Croon\Support;

/**
 * Lets a request finish what must not stop halfway. Some shared hosts
 * disable the functions that ask for it, and a disabled function does not
 * exist: the work then goes on within the host's own limits.
 */
final class LongRequest
{
    /**
     * Gives the request `$seconds` more, and lets it finish if the browser
     * goes away.
     */
    public static function allow(int $seconds): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit($seconds);
        }

        self::outliveClient();
    }

    /** Lets the request go on once the client has left. */
    public static function outliveClient(): void
    {
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
    }
}
