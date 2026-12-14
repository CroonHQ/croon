<?php

declare(strict_types=1);

namespace Croon\Operations;

/**
 * How a logged operation ended.
 */
enum Outcome: string
{
    case Succeeded = 'succeeded';
    case Rejected = 'rejected';
    case Failed = 'failed';
}
