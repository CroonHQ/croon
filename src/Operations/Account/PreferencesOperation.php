<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

use Croon\Auth\Permission;
use Croon\Operations\ForPeople;
use Croon\Users\PersonalPreferences;

/**
 * Base of the operations on the signed-in person's own preferences. Any
 * person may run them for themselves; API tokens have no preferences and
 * are refused with `users_only` (`OperationContext::personId()`).
 */
abstract readonly class PreferencesOperation implements ForPeople
{
    public function __construct(protected PersonalPreferences $preferences) {}

    public function permission(): ?Permission
    {
        return null;
    }
}
