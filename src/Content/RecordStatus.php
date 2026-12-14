<?php

declare(strict_types=1);

namespace Croon\Content;

/**
 * Draft: never published. Published: the site shows the draft as it is.
 * Changed: published, with draft changes the site does not show yet.
 */
enum RecordStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Changed = 'changed';
}
