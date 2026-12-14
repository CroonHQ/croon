<?php

declare(strict_types=1);

namespace Croon\Users;

/**
 * The panel's colour theme a person chose: the system's, or always light or
 * dark.
 */
enum Theme: string
{
    case System = 'system';
    case Light = 'light';
    case Dark = 'dark';
}
