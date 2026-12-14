<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type whose values point at records, by ID: a relation, a link,
 * or the record links inside a rich text. Record operations check that newly
 * linked records exist in the models the field allows, the value index
 * keeps the IDs so `records.links` finds them, and the Content API returns
 * the records instead of their IDs where it is asked to.
 */
interface ReferencesRecords
{
    /**
     * IDs of the models whose records the field may point at.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     * @return list<string>
     */
    public function recordModels(array $settings): array;

    /**
     * The record IDs a valid value points at, each once, in order.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     * @return list<string>
     */
    public function recordIds(mixed $value, array $settings): array;
}
