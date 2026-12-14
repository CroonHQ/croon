<?php

declare(strict_types=1);

namespace Croon\Content;

/**
 * Told of every write to a record, inside the transaction that makes it, so
 * what it writes is saved or rolled back with the change.
 */
interface RecordObserver
{
    public function recordChanged(RecordChange $change): void;
}
