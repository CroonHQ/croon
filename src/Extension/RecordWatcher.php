<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Content\RecordChange;

/**
 * A package told of every write to a record, inside the write's
 * transaction and after the core's own observers, with the services
 * packages are given: such as Pro deleting the private files of a form's
 * submission with it, whichever way the record goes (`records.delete`,
 * deleting its model with its records, a migration, an import that
 * replaces it). What it does in the database is kept or undone with the
 * write; `PrivateFiles::delete()` waits for it to commit. Part of the
 * extension contract (see https://croon.dev/docs/extensions).
 */
interface RecordWatcher
{
    public function recordChanged(RecordChange $change, ExtensionServices $services): void;
}
