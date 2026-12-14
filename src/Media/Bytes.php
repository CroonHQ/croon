<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * Numbers read from a string of bytes, such as an EXIF block, checking the
 * offset first: one past the end is an `UnreadableFile`.
 */
final class Bytes
{
    public static function uint16(string $bytes, int $offset, bool $littleEndian): int
    {
        $value = unpack($littleEndian ? 'v' : 'n', self::slice($bytes, $offset, 2));

        return is_array($value) && is_int($value[1]) ? $value[1] : throw new UnreadableFile('Invalid number.');
    }

    public static function uint32(string $bytes, int $offset, bool $littleEndian): int
    {
        $value = unpack($littleEndian ? 'V' : 'N', self::slice($bytes, $offset, 4));

        return is_array($value) && is_int($value[1]) ? $value[1] : throw new UnreadableFile('Invalid number.');
    }

    private static function slice(string $bytes, int $offset, int $length): string
    {
        if ($offset < 0 || $offset + $length > strlen($bytes)) {
            throw new UnreadableFile('An offset points past the end of the data.');
        }

        return substr($bytes, $offset, $length);
    }
}
