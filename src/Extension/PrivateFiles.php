<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Files a package keeps apart from the media library, such as those sent
 * with a form, under `storage/private/<package>/`, which the web server
 * never serves: they are reached only through the package's own code.
 * Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface PrivateFiles
{
    /**
     * Copies the file at `$tmpPath` in and returns its new ID; `$name` and
     * `$type` are kept as given, as what to call it and send it as.
     */
    public function store(string $tmpPath, string $name, string $type): string;

    /**
     * The file with ID `$id`, or null when there is none.
     */
    public function open(string $id): ?PrivateFile;

    /**
     * Deletes the file with ID `$id`, once the current transaction
     * commits (at once outside one), so a change that rolls back keeps it.
     * An ID with no file is ignored.
     */
    public function delete(string $id): void;

    /**
     * A new path in the package's private folder
     * (`storage/private/<package>/work/`) to write a file at, such as one
     * built in steps before `store()` copies it in. The file is the
     * caller's to remove; one left there more than a day is removed by the
     * scheduler's housekeeping.
     */
    public function workPath(): string;
}
