<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Checks a new list of languages a custom role is limited to. Setting
 * such a limit is Croon Pro's (see https://croon.dev/docs/roles › Roles limited by language): without
 * a registered check, `roles.create` and `roles.update` accept only every
 * language or, on an update, the languages the role already has, and
 * refuse any other list with `pro_required`. With checks, every one must
 * pass. Enforcing a limit a role has stays in Croon either way. Part of
 * the extension contract (see https://croon.dev/docs/extensions).
 */
interface RoleLanguages
{
    /**
     * The error code that refuses limiting a role to `$locales`, answered
     * under `scope.locales`, or null when the role may have them.
     *
     * @param  non-empty-list<string>  $locales  the requested language codes, well formed and without repeats
     * @param  non-empty-list<string>  $projectLocales  the codes of the project's languages, the primary one first
     */
    public function check(array $locales, array $projectLocales): ?string;
}
