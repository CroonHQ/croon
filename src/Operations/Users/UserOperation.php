<?php

declare(strict_types=1);

namespace Croon\Operations\Users;

use Croon\Auth\Permission;
use Croon\Operations\ForPeople;
use Croon\Users\UserAdministration;

/**
 * Base of Croon's own operations on people, listing and deleting them,
 * which only admins run (`users.manage`), as people: API tokens are
 * refused (`users_only`). Inviting and managing a team is Croon Pro's
 * (see https://croon.dev/docs/roles › People).
 */
abstract readonly class UserOperation implements ForPeople
{
    public function __construct(protected UserAdministration $users) {}

    public function permission(): Permission
    {
        return Permission::ManageUsers;
    }

    public function changesData(): bool
    {
        return true;
    }
}
