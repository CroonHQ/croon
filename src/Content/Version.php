<?php

declare(strict_types=1);

namespace Croon\Content;

/**
 * The two versions of a record: what editors work on, and what the site shows.
 */
enum Version: string
{
    case Draft = 'draft';
    case Published = 'published';
}
