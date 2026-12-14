<?php

declare(strict_types=1);

namespace Croon\Auth;

/**
 * What a role may do with the records of a model. Every other action
 * includes reading, and publishing includes unpublishing.
 */
enum ContentAction: string
{
    case Read = 'read';
    case Create = 'create';
    case Edit = 'edit';
    case Publish = 'publish';
    case Delete = 'delete';
}
