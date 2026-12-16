<?php

declare(strict_types=1);

namespace Croon\Config;

/**
 * How this installation's code is updated: `builtin` (the panel downloads,
 * verifies, and installs releases) or `deployment` (the project's own
 * deployment copies the code, so an update installed by the panel would be
 * reverted by the next push). Like the environment, it is changed only by
 * editing config.php (`updates.mode`).
 */
enum UpdateMode: string
{
    case Builtin = 'builtin';
    case Deployment = 'deployment';
}
