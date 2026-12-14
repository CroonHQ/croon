<?php

declare(strict_types=1);

namespace Croon\Content\Query;

use Croon\Database\Connection;

/**
 * One restriction on the records of a model, as SQL, so the Content API's
 * queries (`RecordQuery`) and the panel's record list
 * (`RecordRepository::latest()`) apply filters the same way: a field's
 * indexed values (`Condition`) or the record's own state (`RecordCondition`).
 */
interface Filter
{
    /**
     * The condition on the record aliased `$alias`, adding the parameters
     * it needs under names starting with `$key`; field values come from the
     * value index in the version given as the `:version` parameter, which
     * the caller sets.
     *
     * @param  array<string, scalar|null>  $parameters
     */
    public function where(Connection $connection, string $alias, string $key, array &$parameters): string;
}
