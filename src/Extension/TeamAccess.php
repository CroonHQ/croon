<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Whether several people may sign in to this installation in the current
 * request. Without one registered, Croon lets only one administrator sign
 * in (`SignInLimit::soleAdministrator()`) and suspends everyone else (`SignInLimit`), so a
 * team is Croon Pro's: it registers one that allows it where Pro is
 * activated or needs no activation. Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
interface TeamAccess
{
    public function allowed(): bool;
}
