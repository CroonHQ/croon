<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type whose values hold block instances: sections of a block
 * model, each `{id, type, values}`, with `type` the block model's ID and
 * `values` keyed like a record's. The type checks the shape of its values
 * and which block models they may hold; the content layer checks the
 * values inside each block against its model, through `blocks()` and
 * `withBlocks()`, so the same rules apply to blocks wherever they are
 * placed. The schema checks that the models it names are blocks and that
 * blocks never nest deeper than `Schema::MAXIMUM_BLOCK_DEPTH`.
 */
interface ContainsBlocks
{
    /**
     * IDs of the block models the field's values may hold.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     * @return list<string>
     */
    public function blockModels(array $settings): array;

    /**
     * The block instances a valid value holds, in order.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     * @return list<array{id: string, type: string, values: array<mixed>}>
     */
    public function blocks(mixed $value, array $settings): array;

    /**
     * The value with its block instances replaced, one for one and in the
     * same order as `blocks()` gave them.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, mixed>  $settings  normalized settings
     */
    public function withBlocks(mixed $value, array $blocks, array $settings): mixed;

    /**
     * The value as sites read it, given its blocks already presented for
     * sites (`{id, type, ...values by API name}`) and the records it links
     * to, if it links to any. A type that also serves assets
     * (`ReferencesAssets`) or a link (`ServesRecordLink`) gets the value as
     * those served it.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @param  callable(string): mixed  $record  a linked record as sites read it, or null when they cannot
     * @param  array<string, mixed>  $settings  normalized settings
     */
    public function forSite(mixed $value, array $blocks, callable $record, array $settings): mixed;
}
