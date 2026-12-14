<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * A reduced copy of an image of the media library, made for a package to
 * send elsewhere instead of the original, such as Pro asking an AI
 * provider for an image's alt text: encoded anew (WebP, or JPEG), so none
 * of the original's bytes or metadata go with it. Part of the extension
 * contract (see https://croon.dev/docs/extensions).
 */
final readonly class ImageCopy
{
    /**
     * @param  string  $mime  `image/webp` or `image/jpeg`
     * @param  string  $bytes  the encoded image
     */
    public function __construct(
        public string $mime,
        public string $bytes,
        public int $width,
        public int $height,
    ) {}
}
