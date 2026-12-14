<?php

declare(strict_types=1);

namespace Croon\Users;

/**
 * What a password must be, wherever one is chosen: the installer's first
 * admin, an accepted invitation, a reset, or a change in Preferences.
 */
final class PasswordRules
{
    public const int MINIMUM_LENGTH = 12;

    /** bcrypt ignores everything after 72 bytes. */
    public const int MAXIMUM_BYTES = 72;

    /**
     * The error code of a password that breaks the rules (`invalid`,
     * `too_short`, `too_long`), or null for a valid one.
     */
    public static function violation(mixed $password): ?string
    {
        if (! is_string($password) || str_contains($password, "\0")) {
            return $password === null ? 'required' : 'invalid';
        }

        if (mb_strlen($password) < self::MINIMUM_LENGTH) {
            return 'too_short';
        }

        return strlen($password) > self::MAXIMUM_BYTES ? 'too_long' : null;
    }
}
