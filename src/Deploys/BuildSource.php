<?php

declare(strict_types=1);

namespace Croon\Deploys;

/**
 * Who started a reported build: Croon, when it followed a run of the
 * deploy whose hook had just answered, or someone else (a `git push`, the
 * host's own dashboard).
 */
enum BuildSource: string
{
    case Croon = 'croon';
    case External = 'external';
}
