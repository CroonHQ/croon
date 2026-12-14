<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * What a webhook's request carries: the events as JSON, or nothing, for
 * build hooks (Vercel, Netlify) that only need to be called.
 */
enum PayloadFormat: string
{
    case Json = 'json';
    case Empty = 'empty';
}
