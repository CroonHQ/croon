<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * Where assets can be used, to find those that are not: the fields whose
 * values hold assets (media and SEO fields, or fields holding blocks with
 * them), under which the value index keeps each asset ID a record holds,
 * and the assets the project's settings use.
 */
final readonly class AssetReferences
{
    /**
     * @param  list<string>  $fieldIds
     * @param  list<string>  $assetIds
     */
    public function __construct(
        public array $fieldIds,
        public array $assetIds,
    ) {}
}
