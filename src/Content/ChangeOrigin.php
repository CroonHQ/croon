<?php

declare(strict_types=1);

namespace Croon\Content;

/**
 * What made a write to a record, beyond what the write did: an edit (the
 * panel or an agent through the admin API), restoring a revision, a
 * content package imported, a production seeder run, or a scheduled
 * publication or unpublication. Revisions keep it, so a record's history
 * tells an editor's save from what came with a package.
 */
enum ChangeOrigin: string
{
    case Edit = 'edit';
    case Restore = 'restore';
    case Import = 'import';
    case Seed = 'seed';
    case Schedule = 'schedule';
}
