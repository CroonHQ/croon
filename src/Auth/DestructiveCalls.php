<?php

declare(strict_types=1);

namespace Croon\Auth;

/**
 * What an API token does with destructive operations outside development,
 * chosen by the person who creates it.
 */
enum DestructiveCalls: string
{
    /** Refused: for an agent that should never delete anything. */
    case Never = 'never';

    /** Run once the person the agent works for confirmed the call. */
    case Ask = 'ask';

    /** Run at once: for automation nobody watches, such as a deployment. */
    case Always = 'always';
}
