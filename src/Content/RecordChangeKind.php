<?php

declare(strict_types=1);

namespace Croon\Content;

/**
 * What a write did to a record, as the change log and webhooks see it.
 */
enum RecordChangeKind: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Published = 'published';
    case Unpublished = 'unpublished';
    case Deleted = 'deleted';

    /** Both versions rewritten by a field conversion. */
    case Rewritten = 'rewritten';

    /** Put in another place of its model's manual order; no version changed. */
    case Moved = 'moved';

    /** A sample kept as ordinary content; no version changed, and sites see nothing new. */
    case Kept = 'kept';
}
