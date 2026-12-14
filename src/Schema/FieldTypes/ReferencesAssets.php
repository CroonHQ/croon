<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type whose values hold assets of the media library, by ID: media
 * fields, and the image of an SEO field. Record operations check that
 * newly linked assets exist and fit the field's rules, the library finds
 * where an asset is used through the fields of these types (their values
 * index the asset IDs they hold), and the Content API returns the assets
 * instead of their IDs.
 */
interface ReferencesAssets
{
    /**
     * What the field accepts, read from its settings.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     */
    public function assetRules(array $settings): AssetRules;

    /**
     * The asset IDs a valid value holds, each once, in order.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     * @return list<string>
     */
    public function assetIds(mixed $value, array $settings): array;

    /**
     * A valid value as sites read it: each asset ID replaced by what
     * `$asset` gives for it, or left out when it gives null (an asset
     * deleted since).
     *
     * @param  callable(string): mixed  $asset
     * @param  array<string, mixed>  $settings  normalized settings
     */
    public function withAssets(mixed $value, callable $asset, array $settings): mixed;
}
