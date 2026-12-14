<?php

declare(strict_types=1);

namespace Croon\Media;

use RuntimeException;

/**
 * The picture of a sample image: two hills and a sun in flat colours,
 * which reads as "an image goes here" and is never taken for real
 * content, as placeholder Latin is never taken for real text. It is
 * written as a PNG in plain PHP, with no image extension, so every server
 * draws the same picture; the media library then takes it as any upload.
 * Each `variant` has its own colours, so cards side by side differ.
 */
final readonly class SamplePicture
{
    /** Its longer side, in pixels: enough for the sizes a site asks of a large image. */
    public const int LONG_SIDE = 1600;

    /** Background, sun, far hill, and near hill of each variant, as RGB. */
    private const array PALETTES = [
        ['d9e2ec', 'f4f7fa', 'a9b9cc', '8195ae'],
        ['dce8de', 'f5f8f2', 'a9c4ae', '7fa287'],
        ['f0e6d8', 'fbf8f2', 'd6c0a0', 'b89d78'],
    ];

    public function __construct(
        public int $width,
        public int $height,
        public int $variant,
    ) {}

    /**
     * A picture of the shape `$across`:`$down` whose longer side is
     * `LONG_SIDE`.
     */
    public static function ofRatio(int $across, int $down, int $variant): self
    {
        return $across >= $down
            ? new self(self::LONG_SIDE, max(1, (int) round(self::LONG_SIDE * $down / $across)), $variant)
            : new self(max(1, (int) round(self::LONG_SIDE * $across / $down)), self::LONG_SIDE, $variant);
    }

    /**
     * The picture as a PNG with a palette of its four colours, drawn row
     * by row as runs of one colour.
     */
    public function png(): string
    {
        $short = min($this->width, $this->height);
        $sun = ['x' => 0.76 * $this->width, 'y' => 0.28 * $this->height, 'r' => 0.1 * $short];
        $hills = [
            ['x' => 0.3 * $this->width, 'y' => 0.42 * $this->height, 'spread' => 0.55 * $this->width, 'colour' => "\x02"],
            ['x' => 0.66 * $this->width, 'y' => 0.56 * $this->height, 'spread' => 0.5 * $this->width, 'colour' => "\x03"],
        ];
        $rows = '';

        for ($y = 0; $y < $this->height; $y++) {
            $row = str_repeat("\x00", $this->width);
            $dy = abs($y - $sun['y']);

            if ($dy <= $sun['r']) {
                $half = sqrt($sun['r'] ** 2 - $dy ** 2);
                $row = $this->fill($row, $sun['x'] - $half, $sun['x'] + $half, "\x01");
            }

            foreach ($hills as $hill) {
                if ($y >= $hill['y']) {
                    $half = ($y - $hill['y']) / max(1, $this->height - $hill['y']) * $hill['spread'];
                    $row = $this->fill($row, $hill['x'] - $half, $hill['x'] + $half, $hill['colour']);
                }
            }

            // Each row starts with its filter type: none.
            $rows .= "\x00" . $row;
        }

        $data = gzcompress($rows, 9);

        if ($data === false) {
            throw new RuntimeException('Could not compress the sample picture.');
        }

        $palette = implode('', array_map(static fn(string $colour): string => (string) hex2bin($colour), self::PALETTES[$this->variant % count(self::PALETTES)]));

        return "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', $this->width, $this->height, 8, 3, 0, 0, 0))
            . self::chunk('PLTE', $palette)
            . self::chunk('IDAT', $data)
            . self::chunk('IEND', '');
    }

    /**
     * `$row` with the pixels from `$from` to `$to` in `$colour`, within the picture.
     */
    private function fill(string $row, float $from, float $to, string $colour): string
    {
        $start = max(0, (int) floor($from));
        $end = min($this->width - 1, (int) ceil($to));

        return $end < $start ? $row : substr_replace($row, str_repeat($colour, $end - $start + 1), $start, $end - $start + 1);
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}
