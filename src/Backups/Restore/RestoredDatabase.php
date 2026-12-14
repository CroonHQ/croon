<?php

declare(strict_types=1);

namespace Croon\Backups\Restore;

use Croon\Backups\BackupFailed;
use Croon\Jobs\BatchLimits;

/**
 * The database of a backup being restored, made ready beside the one in
 * use, so nothing of it changes until `replace()` puts the backup's in its
 * place at once. One implementation for each driver.
 */
interface RestoredDatabase
{
    /**
     * Continues getting the backup's database ready from `$position`, and
     * returns where the next batch continues, or null once it is ready.
     * Running a batch again from the same position leaves the same result.
     *
     * @throws BackupFailed
     */
    public function prepare(int $position, BatchLimits $limits): ?int;

    /**
     * Puts the prepared tables in place of the installation's, all of them
     * or, when it throws, none.
     */
    public function replace(): void;

    /**
     * Removes what `prepare()` and `replace()` left beside the tables in use.
     */
    public function clean(): void;
}
