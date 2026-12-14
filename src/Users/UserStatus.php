<?php

declare(strict_types=1);

namespace Croon\Users;

/**
 * Where a person's account stands. Invited people have no password until
 * they accept their invitation; deactivated people cannot sign in, and
 * their sessions and API tokens stop working. Deleted people are erased
 * but keep their ID, so what they did stays theirs, anonymously
 * (`PersonDeletion`).
 */
enum UserStatus: string
{
    case Active = 'active';
    case Invited = 'invited';
    case Deactivated = 'deactivated';
    case Deleted = 'deleted';
}
