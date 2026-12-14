<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * The part of an image a derived size shows (`x`, `y`, `width`, `height`,
 * in pixels of the image turned the right way up) and the size it is
 * scaled to (`targetWidth`, `targetHeight`).
 */
final readonly class Frame
{
    /**
     * @param  int<0, max>  $x
     * @param  int<0, max>  $y
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     * @param  int<1, max>  $targetWidth
     * @param  int<1, max>  $targetHeight
     */
    public function __construct(
        public int $x,
        public int $y,
        public int $width,
        public int $height,
        public int $targetWidth,
        public int $targetHeight,
    ) {}
}
