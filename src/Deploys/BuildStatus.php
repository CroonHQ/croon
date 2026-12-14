<?php

declare(strict_types=1);

namespace Croon\Deploys;

/**
 * Where a reported build stands: under way until it reports its end.
 */
enum BuildStatus: string
{
    case Building = 'building';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
