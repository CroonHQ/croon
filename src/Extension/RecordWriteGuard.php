<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Auth\Actor;

/**
 * Keeps a record to the one person editing it, such as Pro's edit locks:
 * asked before an operation changes a record's draft or deletes it, it
 * names who holds the record when that is not `$actor`, and the operation
 * is refused (409 `locked`, with `holder`). Publishing and unpublishing
 * leave the draft as it is, so they are never asked. Part of the extension
 * contract (see https://croon.dev/docs/extensions).
 */
interface RecordWriteGuard
{
    public function holder(Actor $actor, string $recordId, ExtensionServices $services): ?RecordHolder;
}
