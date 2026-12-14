<?php

declare(strict_types=1);

namespace Croon\Media;

use Imagick;
use ImagickException;
use ImagickPixel;
use RuntimeException;

/**
 * Derived images with the Imagick extension, when the server has it. The
 * first frame of an animated GIF is used, metadata is stripped, and
 * transparency becomes white in JPEG.
 */
final readonly class ImagickProcessor implements ImageProcessor
{
    private const array FORMATS = ['webp' => 'WEBP', 'jpg' => 'JPEG', 'png' => 'PNG', 'avif' => 'AVIF'];

    private const array READS = ['image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/gif' => 'GIF', 'image/webp' => 'WEBP', 'image/avif' => 'AVIF'];

    public function reads(string $mime): bool
    {
        return isset(self::READS[$mime]) && Imagick::queryFormats(self::READS[$mime]) !== [];
    }

    public function writes(): array
    {
        return array_keys(array_filter(self::FORMATS, static fn(string $format): bool => Imagick::queryFormats($format) !== []));
    }

    public function render(string $source, string $mime, int $orientation, Frame $frame, string $format, string $destination): void
    {
        try {
            $image = new Imagick();
            // Only the first frame of an animation.
            $image->readImage($source . '[0]');
            self::orient($image, $orientation);
            $image->cropImage($frame->width, $frame->height, $frame->x, $frame->y);
            $image->setImagePage(0, 0, 0, 0);
            $image->resizeImage($frame->targetWidth, $frame->targetHeight, Imagick::FILTER_LANCZOS, 1);
            $image->stripImage();

            if ($format === 'jpg') {
                $image->setImageBackgroundColor(new ImagickPixel('white'));
                $image->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
                $image->setInterlaceScheme(Imagick::INTERLACE_PLANE);
            }

            $image->setImageFormat(self::FORMATS[$format] ?? throw new RuntimeException('Unknown format.'));
            $image->setImageCompressionQuality(match ($format) {
                'jpg' => 82,
                'avif' => 60,
                default => 80,
            });

            if (file_put_contents($destination, $image->getImageBlob()) === false) {
                throw new RuntimeException('The image could not be written.');
            }
        } catch (ImagickException $exception) {
            throw new RuntimeException('The image could not be processed.', previous: $exception);
        }
    }

    /**
     * Turns the image as its EXIF orientation says (Imagick rotates
     * clockwise; `flop` mirrors left to right).
     */
    private static function orient(Imagick $image, int $orientation): void
    {
        $background = new ImagickPixel('none');

        match ($orientation) {
            2 => $image->flopImage(),
            3 => $image->rotateImage($background, 180),
            4 => $image->flipImage(),
            5 => $image->rotateImage($background, 90) && $image->flopImage(),
            6 => $image->rotateImage($background, 90),
            7 => $image->rotateImage($background, 270) && $image->flopImage(),
            8 => $image->rotateImage($background, 270),
            default => true,
        };

        $image->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
    }
}
