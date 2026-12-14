<?php

declare(strict_types=1);

namespace Croon\Users;

/**
 * What a one-time account link is for, and how long it stays valid.
 */
enum LinkPurpose: string
{
    /** Lets an invited person choose their name and password. */
    case Invitation = 'invitation';

    /** Lets a person choose a new password. */
    case PasswordReset = 'reset';

    /**
     * ISO 8601 duration after which an unused link stops working.
     */
    public function lifetime(): string
    {
        return match ($this) {
            self::Invitation => 'P7D',
            self::PasswordReset => 'P1D',
        };
    }
}
