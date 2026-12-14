<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type whose values may be lists (relations, galleries, several
 * choices, blocks). Sites read an empty one as an empty list, never null,
 * so they can always loop over it.
 */
interface ServesList
{
    /**
     * Whether a field with these settings holds a list; a single block, for
     * one, is an object.
     *
     * @param  array<string, mixed>  $settings
     */
    public function servesList(array $settings): bool;
}
