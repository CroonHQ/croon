<?php

declare(strict_types=1);

namespace Croon\Config;

/**
 * Whether models, fields, and languages can change in this installation.
 * Open while a site is being built; locked once it is live, so the structure
 * the site's frontend relies on cannot change by mistake. Like the
 * environment, it is changed only by editing config.php.
 */
enum SchemaEditing: string
{
    case Open = 'open';
    case Locked = 'locked';

    /**
     * Development copies are built in place; staging and production receive
     * their structure from the project's repository.
     */
    public static function defaultFor(Environment $environment): self
    {
        return $environment === Environment::Development ? self::Open : self::Locked;
    }
}
