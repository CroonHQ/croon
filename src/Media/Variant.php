<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * A derived size of an image, named in its URL: `w640` scales it to 640
 * pixels wide, keeping its proportions; `w640-16x9` crops it to 16:9 around
 * its focal point first. Only widths and aspects of these allow-lists
 * exist, so nobody can fill the disk by asking for arbitrary sizes, and a
 * derived image is never larger than its original: wider sizes do not
 * exist for it.
 */
final readonly class Variant
{
    /** @var list<int> */
    public const array WIDTHS = [160, 320, 640, 960, 1280, 1920, 2560];

    /** @var list<string> */
    public const array ASPECTS = ['1x1', '4x3', '3x4', '3x2', '2x3', '4x5', '16x9', '9x16'];

    public const string SEGMENT_PATTERN = 'w[0-9]{3,4}(?:-[0-9]{1,2}x[0-9]{1,2})?';

    /**
     * @param  array{0: int, 1: int}|null  $aspect
     */
    public function __construct(
        public int $width,
        public ?array $aspect = null,
    ) {}

    /**
     * The variant a URL segment names, or null when it is not one of the
     * allowed sizes.
     */
    public static function parse(string $segment): ?self
    {
        if (preg_match('/^w([1-9][0-9]*)(?:-([1-9][0-9]*)x([1-9][0-9]*))?$/', $segment, $match) !== 1) {
            return null;
        }

        $width = (int) $match[1];
        $across = $match[2] ?? '';
        $down = $match[3] ?? '';
        $aspect = $across === '' ? null : "{$across}x{$down}";

        if (! in_array($width, self::WIDTHS, true) || ($aspect !== null && ! in_array($aspect, self::ASPECTS, true))) {
            return null;
        }

        return new self($width, $aspect === null ? null : [(int) $across, (int) $down]);
    }

    public function segment(): string
    {
        return 'w' . $this->width . ($this->aspect === null ? '' : "-{$this->aspect[0]}x{$this->aspect[1]}");
    }

    /**
     * What to cut from an image of `$width` × `$height` (already turned the
     * right way up) and the size to scale it to; null when the variant would
     * enlarge it.
     */
    public function frame(int $width, int $height, FocalPoint $focus): ?Frame
    {
        $target = $this->width;

        if ($width < 1 || $height < 1 || $target < 1) {
            return null;
        }

        if ($this->aspect === null) {
            return $target > $width ? null : new Frame(0, 0, $width, $height, $target, max(1, (int) round($height * $target / $width)));
        }

        [$across, $down] = $this->aspect;
        // The largest area of that aspect that fits, around the focal point.
        $cropWidth = max(1, min($width, (int) floor($height * $across / $down)));
        $cropHeight = max(1, min($height, (int) floor($cropWidth * $down / $across)));

        if ($target > $cropWidth) {
            return null;
        }

        $x = max(0, (int) round(min(max($focus->x * $width - $cropWidth / 2, 0), $width - $cropWidth)));
        $y = max(0, (int) round(min(max($focus->y * $height - $cropHeight / 2, 0), $height - $cropHeight)));

        return new Frame($x, $y, $cropWidth, $cropHeight, $target, max(1, (int) round($target * $down / $across)));
    }
}
