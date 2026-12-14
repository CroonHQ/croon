<?php

declare(strict_types=1);

namespace Croon\Media;

use RuntimeException;

/**
 * Makes derived images: reads an original, turns it the right way up, cuts
 * a frame, scales it, and encodes it in a format. Croon uses Imagick
 * when the server has it and GD otherwise (`ImageProcessors::detect`).
 */
interface ImageProcessor
{
    /**
     * Whether it can read images of this media type.
     */
    public function reads(string $mime): bool;

    /**
     * The formats it can write, by extension: some of `webp`, `jpg`, `png`,
     * and `avif`.
     *
     * @return list<string>
     */
    public function writes(): array;

    /**
     * Writes the derived image to `$destination`.
     *
     * @param  int  $orientation  the original's EXIF orientation, 1 to 8
     *
     * @throws RuntimeException when the image cannot be processed
     */
    public function render(string $source, string $mime, int $orientation, Frame $frame, string $format, string $destination): void;
}
