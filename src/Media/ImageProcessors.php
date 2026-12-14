<?php

declare(strict_types=1);

namespace Croon\Media;

use Imagick;

/**
 * Chooses how this server processes images: Imagick, which reads more
 * formats and resizes better, when the extension is loaded, and GD, which
 * the installer recommends, otherwise; null when it has neither, and images
 * are then served only as uploaded.
 */
final class ImageProcessors
{
    public static function detect(): ?ImageProcessor
    {
        if (extension_loaded('imagick') && class_exists(Imagick::class)) {
            return new ImagickProcessor();
        }

        return extension_loaded('gd') ? new GdProcessor() : null;
    }
}
