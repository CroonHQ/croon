<?php

declare(strict_types=1);

namespace Croon\Schema;

use RuntimeException;

/**
 * The lock that makes writes about the schema take turns: a change to the
 * files (`SchemaEditor`) and recording what was applied without one
 * (`PendingChanges`, for installations from before snapshots). It covers
 * the files, not the database: what is recorded is committed with the
 * operation's transaction.
 */
final readonly class SchemaLock
{
    public function __construct(private string $file) {}

    /**
     * Runs `$callback` while holding the lock, and returns its result.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function hold(callable $callback): mixed
    {
        $lock = fopen($this->file, 'c');

        if ($lock === false) {
            throw new RuntimeException(sprintf('Cannot open %s.', $this->file));
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException(sprintf('Cannot lock %s.', $this->file));
            }

            return $callback();
        } finally {
            fclose($lock);
        }
    }
}
