<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * The schema Croon runs on: the one applied, not the files on disk. Files
 * that arrive by upload or pull take effect only once applied, so invalid
 * or half-uploaded files never reach editors or sites; until then they are
 * pending changes (see `PendingChanges`). Everything that serves content or
 * data reads this; what edits, validates, or compares the files reads
 * `SchemaFiles`.
 *
 * An installation that applied nothing yet runs on a schema without models
 * in the languages of `project.json` (the default ones while it is
 * invalid), so models uploaded before the first apply wait for it. One
 * that applied a schema but keeps no snapshot that reads (it predates
 * snapshots and its files changed since, or the snapshot uses a field type
 * this version no longer knows) runs on the files, as before snapshots.
 */
final readonly class LiveSchema
{
    public function __construct(
        private SchemaFiles $files,
        private SchemaState $state,
    ) {}

    /**
     * @throws SchemaInvalid when it falls back on the files and they are invalid
     */
    public function load(): Schema
    {
        if ($this->state->appliedHash() === null) {
            return $this->empty();
        }

        return $this->files->applied($this->state) ?? $this->files->load();
    }

    /**
     * A schema without models in the languages of `project.json`.
     */
    private function empty(): Schema
    {
        $project = array_intersect_key($this->files->read(), [SchemaFiles::PROJECT_FILE => true]);

        try {
            return new Schema(locales: $this->files->parse($project)->locales);
        } catch (SchemaInvalid) {
            return new Schema();
        }
    }
}
