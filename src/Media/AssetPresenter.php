<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Support\Timestamp;

/**
 * Turns assets into API responses, with the URLs of their file and, for
 * images the server can process, of their derived sizes. Every URL carries
 * the asset's revision in its path (`r3/`), which changes with its file or
 * focal point, so caches never keep an old version.
 *
 * Derived sizes come in WebP, when the server writes it, and in the
 * original's own format (JPEG for JPEG, PNG for PNG and GIF, WebP for
 * WebP, AVIF for AVIF when the server writes it), at each allowed width up
 * to the original's. An image too large to process that has a working copy
 * has them in the copy's format, up to the copy's width.
 */
final readonly class AssetPresenter
{
    /** The derived width the panel shows in its grids and cards. */
    public const int THUMBNAIL_WIDTH = 320;

    /**
     * @param  string  $base  prepended to paths: the installation's URL for sites, `''` for the panel
     */
    public function __construct(
        private DerivedImages $derived,
        private string $base = '',
    ) {}

    /**
     * For the panel: every language's alt text and title, paths from the
     * installation's root, the folder it is filed in (null for the root),
     * whether it is a sample file, and the formats and widest width of its
     * derived sizes (none when the server cannot process it), from which
     * the panel builds their URLs.
     *
     * @return array<string, mixed>
     */
    public function forEditor(Asset $asset): array
    {
        $widths = $this->derived->widths($asset);

        return [
            'id' => $asset->id,
            'kind' => $asset->kind->value,
            'mime' => $asset->mime,
            'size' => $asset->size,
            'name' => $asset->name,
            'file' => $asset->file,
            'url' => $this->url($asset),
            'thumbnail' => $this->thumbnail($asset),
            'width' => $asset->width,
            'height' => $asset->height,
            'focalPoint' => $asset->focalPoint?->toArray(),
            'alt' => (object) $asset->alt,
            'title' => (object) $asset->title,
            'formats' => $this->derived->derivable($asset) ? $this->derived->formats($asset) : [],
            'maxDerivedWidth' => $widths === [] ? null : max($widths),
            'folder' => $asset->folderId,
            'sample' => $asset->sample,
            'createdAt' => self::iso($asset->createdAt),
            'updatedAt' => self::iso($asset->updatedAt),
        ];
    }

    /**
     * For sites: absolute URLs, and the alt text and title in `$locale`,
     * or else in `$fallback` (the primary language), or null. With
     * `$placeholder`, also the image's placeholder (`Placeholders`).
     *
     * @return array<string, mixed>
     */
    public function forSite(Asset $asset, string $locale, string $fallback, bool $placeholder = false): array
    {
        $derivable = $this->derived->derivable($asset);

        return [
            'id' => $asset->id,
            'kind' => $asset->kind->value,
            'mime' => $asset->mime,
            'size' => $asset->size,
            'name' => $asset->file,
            'url' => $this->url($asset),
            'width' => $asset->width,
            'height' => $asset->height,
            'alt' => $asset->alt[$locale] ?? $asset->alt[$fallback] ?? null,
            'title' => $asset->title[$locale] ?? $asset->title[$fallback] ?? null,
            'focalPoint' => ($asset->focalPoint ?? ($asset->kind === AssetKind::Image ? FocalPoint::center() : null))?->toArray(),
            'srcset' => $derivable ? $this->srcset($asset) : null,
            'urlTemplate' => $derivable
                ? "{$this->base}/media/{$asset->id}/r{$asset->revision}/{variant}/{$asset->stem()}.{format}"
                : null,
            ...($placeholder ? ['placeholder' => $asset->placeholder] : []),
        ];
    }

    /**
     * The derived widths in each format, ready for `<source srcset>`, by
     * media type: `"…/r1/w320/photo.webp 320w, …/r1/w640/photo.webp 640w"`.
     * Null when the image is narrower than the smallest width.
     *
     * @return array<string, string>|null
     */
    private function srcset(Asset $asset): ?array
    {
        $widths = $this->derived->widths($asset);

        if ($widths === []) {
            return null;
        }

        $srcset = [];

        foreach ($this->derived->formats($asset) as $format) {
            $srcset[DerivedImages::MEDIA_TYPES[$format]] = implode(', ', array_map(
                fn(int $width): string => $this->variantUrl($asset, new Variant($width), $format) . " {$width}w",
                $widths,
            ));
        }

        return $srcset;
    }

    /**
     * What the panel shows in grids: the thumbnail's derived width, or the
     * file itself for an image no wider than that. The original of a
     * working copy is never small, so it takes the copy's widest size.
     */
    private function thumbnail(Asset $asset): ?string
    {
        if ($asset->kind !== AssetKind::Image) {
            return null;
        }

        $formats = $this->derived->derivable($asset) ? $this->derived->formats($asset) : [];
        $widths = array_filter($this->derived->widths($asset), static fn(int $width): bool => $width <= self::THUMBNAIL_WIDTH);

        if ($formats === [] || $widths === [] || ($asset->copy === null && (int) $asset->width <= self::THUMBNAIL_WIDTH)) {
            return $this->url($asset);
        }

        return $this->variantUrl($asset, new Variant(max($widths)), $formats[0]);
    }

    private function url(Asset $asset): string
    {
        return $this->prefix() . $asset->path();
    }

    private function variantUrl(Asset $asset, Variant $variant, string $format): string
    {
        return $this->prefix() . "media/{$asset->id}/r{$asset->revision}/{$variant->segment()}/{$asset->stem()}.{$format}";
    }

    /**
     * Paths are relative to the installation for the panel, which adds its
     * own base, and absolute for sites.
     */
    private function prefix(): string
    {
        return $this->base === '' ? '' : $this->base . '/';
    }

    private static function iso(string $stored): string
    {
        return Timestamp::parse($stored)->format('Y-m-d\TH:i:s\Z');
    }
}
