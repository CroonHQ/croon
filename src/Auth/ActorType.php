<?php

declare(strict_types=1);

namespace Croon\Auth;

/**
 * Who is acting: a person signed in to the panel, an API token, the
 * scheduler publishing or unpublishing a record on behalf of the person
 * or token who planned it (see `Actor::scheduler()`), or the system
 * itself, for what nobody signed in does, such as a form's submission
 * sent from a site (see `Actor::system()`).
 */
enum ActorType: string
{
    case User = 'user';
    case Token = 'token';
    case Scheduler = 'scheduler';
    case System = 'system';
}
