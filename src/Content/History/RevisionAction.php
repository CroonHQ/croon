<?php

declare(strict_types=1);

namespace Croon\Content\History;

/**
 * What a revision records: the record created, its draft saved, the draft
 * published, the record taken off the site, or both versions written by a
 * content package for a record that was already here.
 */
enum RevisionAction: string
{
    case Created = 'created';
    case Saved = 'saved';
    case Published = 'published';
    case Unpublished = 'unpublished';
    case Imported = 'imported';
}
