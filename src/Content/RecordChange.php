<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\Model;

/**
 * One write to a record: the record as it stands after it (before it, for a
 * deletion) and its model, and whether the published version changed, which
 * is what sites see (for a move, whether the record has one). `renumbered`
 * marks a record given a new position only because another one moved and
 * the model's records were numbered again: the change log keeps it, but it
 * is no move of its own. `origin` says what made the write (see
 * `ChangeOrigin`), which revisions keep. `before` is the record as it was
 * when the write replaced it whole (a package's import of a record with
 * the same UUID), so what its earlier values named can be let go; null
 * for every other write.
 */
final readonly class RecordChange
{
    public function __construct(
        public RecordChangeKind $kind,
        public Record $record,
        public Model $model,
        public bool $published,
        public bool $renumbered = false,
        public ChangeOrigin $origin = ChangeOrigin::Edit,
        public ?Record $before = null,
    ) {}
}
