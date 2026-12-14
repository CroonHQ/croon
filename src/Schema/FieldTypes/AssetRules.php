<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Media\Asset;
use Croon\Media\AssetKind;

/**
 * The assets a media field accepts: of some kinds, not of some media
 * types (an SEO image is never an SVG, which social networks do not show),
 * and optionally of a file size within limits, in bytes, and with some
 * extensions only.
 */
final readonly class AssetRules
{
    /**
     * @param  list<AssetKind>  $kinds
     * @param  list<string>  $refusedTypes  media types refused within those kinds
     * @param  list<string>  $extensions  the only extensions accepted within those kinds, as stored names have them; any when empty
     */
    public function __construct(
        public array $kinds,
        public ?int $minSize = null,
        public ?int $maxSize = null,
        public array $refusedTypes = [],
        public array $extensions = [],
    ) {}

    /**
     * Why the field does not accept the asset (`kind_not_allowed`,
     * `unsupported_type`, `extension_not_allowed`, `file_too_small`, `file_too_large`), or null when
     * it does.
     */
    public function check(Asset $asset): ?string
    {
        return match (true) {
            ! in_array($asset->kind, $this->kinds, true) => 'kind_not_allowed',
            in_array($asset->mime, $this->refusedTypes, true) => 'unsupported_type',
            $this->extensions !== [] && ! in_array($asset->extension(), $this->extensions, true) => 'extension_not_allowed',
            $this->minSize !== null && $asset->size < $this->minSize => 'file_too_small',
            $this->maxSize !== null && $asset->size > $this->maxSize => 'file_too_large',
            default => null,
        };
    }
}
