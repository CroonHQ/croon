<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * How large an image the server can process without running out of memory.
 * Decoding holds every pixel in memory (GD takes about 5 bytes a pixel,
 * Imagick about 8, and the resized copy needs room too), so an image may
 * have at most one pixel for every 10 bytes of PHP's `memory_limit`, and
 * never more than 50 megapixels. A lower limit is raised for the request
 * where the host allows it, so photos of up to 50 megapixels fit; where it
 * does not, that is about 12 megapixels with 128 MB and 25 with 256 MB.
 * Larger images are kept and served as uploaded, without derived sizes.
 */
final readonly class ImageLimits
{
    public const int MAX_PIXELS = 50_000_000;

    private const int BYTES_PER_PIXEL = 10;

    /** Enough memory for the largest image processed. */
    private const string MEMORY_WANTED = '512M';

    public int $maxPixels;

    /**
     * @param  int|null  $maxPixels  the limit itself, for tests; by default from `memory_limit`
     */
    public function __construct(?int $maxPixels = null)
    {
        $this->maxPixels = $maxPixels ?? self::fromMemoryLimit(self::raisedMemoryLimit());
    }

    public function allows(int $width, int $height): bool
    {
        return $width * $height <= $this->maxPixels;
    }

    /**
     * PHP's `memory_limit`, raised first when it is lower than an image of
     * the largest size needs and the host lets a script change it.
     */
    private static function raisedMemoryLimit(): string
    {
        $limit = (string) ini_get('memory_limit');
        $bytes = self::bytes($limit);

        if ($bytes > 0 && $bytes < self::bytes(self::MEMORY_WANTED) && function_exists('ini_set')) {
            ini_set('memory_limit', self::MEMORY_WANTED);
        }

        return (string) ini_get('memory_limit');
    }

    private static function fromMemoryLimit(string $limit): int
    {
        $bytes = self::bytes($limit);

        return $bytes <= 0 ? self::MAX_PIXELS : min(self::MAX_PIXELS, intdiv($bytes, self::BYTES_PER_PIXEL));
    }

    /**
     * A size written as PHP's ini settings write them (`128M`, `1G`, `-1`), in bytes.
     */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
