<?php

declare(strict_types=1);

namespace Croon\Media;

use GdImage;
use RuntimeException;

/**
 * Derived images with PHP's GD extension, which most hosts have. The
 * first frame of an animated GIF is used. Transparency is kept in PNG,
 * WebP, and AVIF, and becomes white in JPEG.
 */
final readonly class GdProcessor implements ImageProcessor
{
    public function reads(string $mime): bool
    {
        $types = imagetypes();

        return match ($mime) {
            'image/jpeg' => ($types & IMG_JPG) !== 0,
            'image/png' => ($types & IMG_PNG) !== 0,
            'image/gif' => ($types & IMG_GIF) !== 0,
            'image/webp' => ($types & IMG_WEBP) !== 0,
            'image/avif' => ($types & IMG_AVIF) !== 0,
            default => false,
        };
    }

    public function writes(): array
    {
        $types = imagetypes();

        return array_values(array_filter([
            ($types & IMG_WEBP) !== 0 ? 'webp' : null,
            ($types & IMG_JPG) !== 0 ? 'jpg' : null,
            ($types & IMG_PNG) !== 0 ? 'png' : null,
            ($types & IMG_AVIF) !== 0 ? 'avif' : null,
        ], is_string(...)));
    }

    public function render(string $source, string $mime, int $orientation, Frame $frame, string $format, string $destination): void
    {
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($source),
            'image/png' => @imagecreatefrompng($source),
            'image/gif' => @imagecreatefromgif($source),
            'image/webp' => @imagecreatefromwebp($source),
            'image/avif' => @imagecreatefromavif($source),
            default => false,
        };

        if (! $image instanceof GdImage) {
            throw new RuntimeException('The image could not be read.');
        }

        $image = self::orient($image, $orientation);
        $output = imagecreatetruecolor($frame->targetWidth, $frame->targetHeight);

        if ($output === false) {
            throw new RuntimeException('The image could not be created.');
        }

        if ($format === 'jpg') {
            imagefill($output, 0, 0, (int) imagecolorallocate($output, 255, 255, 255));
            imageinterlace($output, true);
        } else {
            imagealphablending($output, false);
            imagesavealpha($output, true);
            imagefill($output, 0, 0, (int) imagecolorallocatealpha($output, 0, 0, 0, 127));
        }

        imagecopyresampled($output, $image, 0, 0, $frame->x, $frame->y, $frame->targetWidth, $frame->targetHeight, $frame->width, $frame->height);

        $written = match ($format) {
            'webp' => imagewebp($output, $destination, 80),
            'jpg' => imagejpeg($output, $destination, 82),
            'png' => imagepng($output, $destination, 6),
            'avif' => imageavif($output, $destination, 60, 6),
            default => false,
        };

        if (! $written) {
            throw new RuntimeException('The image could not be written.');
        }
    }

    /**
     * The image turned as its EXIF orientation says (GD rotates
     * counterclockwise).
     */
    private static function orient(GdImage $image, int $orientation): GdImage
    {
        $rotation = match ($orientation) {
            3 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };

        if ($rotation !== 0) {
            $rotated = imagerotate($image, $rotation, 0);
            $image = $rotated instanceof GdImage ? $rotated : throw new RuntimeException('The image could not be rotated.');
        }

        $flip = match ($orientation) {
            2, 5, 7 => IMG_FLIP_HORIZONTAL,
            4 => IMG_FLIP_VERTICAL,
            default => null,
        };

        if ($flip !== null) {
            imageflip($image, $flip);
        }

        return $image;
    }
}
