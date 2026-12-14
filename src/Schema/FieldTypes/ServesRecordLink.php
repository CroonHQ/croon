<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type whose values may point at a record: sites read what they need
 * to build its address themselves, as it is now, so renaming its slug breaks
 * no link.
 */
interface ServesRecordLink extends ReferencesRecords
{
    /**
     * A stored value as sites read it, or null when its record cannot be
     * shown: `$target` gives the record's model, slug, and title, or null
     * for such a record. A type that also holds blocks (`ContainsBlocks`)
     * gets what this answers as the value its `forSite()` presents.
     *
     * @param  callable(string): (array{model: string, slug: string|null, title: string|null}|null)  $target
     * @param  array<string, mixed>  $settings  normalized settings
     * @return array<string, mixed>|null
     */
    public function linkForSite(mixed $value, callable $target, array $settings): ?array;
}
