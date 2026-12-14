<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * What applied an entry of the schema's history (`SchemaApplications`):
 * an apply of pending changes, or the starting schema of an installation
 * made from a package or with the example project, which has nothing to
 * back up (see `StartingSchema`).
 */
enum ApplicationOrigin: string
{
    case Apply = 'apply';
    case Package = 'package';
    case Example = 'example';
}
