<?php

declare(strict_types=1);

namespace Croon\Media;

use ArithmeticError;
use RuntimeException;
use ValueError;

/**
 * Copies an uploaded image without the metadata that can give away where it
 * was taken and by whom, without re-encoding it, so the picture stays
 * exactly as uploaded:
 *
 * - JPEG: drops EXIF (location, camera, dates, thumbnail), XMP, IPTC and
 *   other Photoshop data, and comments (APP1, APP3 to APP13, APP15, COM,
 *   and APP2 other than the colour profile). It keeps JFIF (APP0), the
 *   colour profile (APP2 `ICC_PROFILE`), and Adobe's colour transform
 *   (APP14), and writes a minimal EXIF block with only the orientation, so
 *   the image keeps its way up.
 * - PNG: drops EXIF (`eXIf`), text chunks (`tEXt`, `zTXt`, `iTXt`, where
 *   XMP lives too), and the modification time (`tIME`).
 * - WebP: drops the `EXIF` and `XMP ` chunks and their flags.
 *
 * GIF and AVIF, and every other kind of file, are copied as they are. Files
 * are read and written in a stream, so their size does not count against
 * PHP's memory. Every length and offset is checked against the file: a
 * structure that cannot be read throws `UnreadableFile`, never a PHP error.
 */
final readonly class MetadataStripper
{
    /** @var list<string> */
    public const array PNG_DROPPED = ['eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME'];

    /** @var list<string> */
    public const array WEBP_DROPPED = ['EXIF', 'XMP '];

    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

    /**
     * Whether a JPEG segment before the image data is metadata to remove.
     */
    public static function dropsJpegSegment(int $marker, string $data): bool
    {
        return $marker === 0xE1 || $marker === 0xFE || $marker === 0xEF
            || ($marker >= 0xE3 && $marker <= 0xED)
            || ($marker === 0xE2 && ! str_starts_with($data, "ICC_PROFILE\0"));
    }

    /**
     * The EXIF orientation of a JPEG (1 to 8), or 1 when it has none or is
     * another kind of file: other formats rarely carry one, and browsers
     * apply it to JPEG only.
     *
     * @throws UnreadableFile
     */
    public function orientation(string $path, FileType $type): int
    {
        if ($type->mime !== 'image/jpeg') {
            return 1;
        }

        return self::guarded(function () use ($path): int {
            $handle = self::open($path, 'rb');

            try {
                foreach (self::jpegSegments(new ByteReader($handle)) as [$marker, $data]) {
                    if ($marker === 0xE1 && str_starts_with($data, "Exif\0\0")) {
                        return self::exifOrientation(substr($data, 6));
                    }
                }
            } finally {
                fclose($handle);
            }

            return 1;
        });
    }

    /**
     * Writes `$source` to `$destination` without its metadata.
     *
     * @throws UnreadableFile
     */
    public function strip(string $source, string $destination, FileType $type): void
    {
        self::guarded(function () use ($source, $destination, $type): bool {
            $input = self::open($source, 'rb');
            $output = self::open($destination, 'wb');

            try {
                $reader = new ByteReader($input);

                match ($type->mime) {
                    'image/jpeg' => self::stripJpeg($reader, $input, $output),
                    'image/png' => self::stripPng($reader, $output),
                    'image/webp' => self::stripWebp($reader, $output),
                    default => self::copy($input, $output, $reader->size),
                };
            } finally {
                fclose($input);
                fclose($output);
            }

            return true;
        });
    }

    /**
     * Runs a parser, turning PHP's own errors on crafted input (an `unpack`
     * past the end, an overflow) into `UnreadableFile`.
     *
     * @template T
     *
     * @param  callable(): T  $parse
     * @return T
     */
    private static function guarded(callable $parse): mixed
    {
        try {
            return $parse();
        } catch (ValueError|ArithmeticError $error) {
            throw new UnreadableFile('The file\'s structure cannot be read.', previous: $error);
        }
    }

    /**
     * @param  resource  $input
     * @param  resource  $output
     */
    private static function stripJpeg(ByteReader $reader, $input, $output): void
    {
        $kept = [];
        $orientation = 1;

        foreach (self::jpegSegments($reader) as [$marker, $data]) {
            if ($marker === 0xE1 && str_starts_with($data, "Exif\0\0")) {
                $orientation = self::exifOrientation(substr($data, 6));
            }

            if (! self::dropsJpegSegment($marker, $data)) {
                $kept[] = [$marker, $data];
            }
        }

        self::write($output, "\xFF\xD8");
        $exif = $orientation === 1 ? null : [0xE1, self::orientationExif($orientation)];

        foreach ($kept as $index => [$marker, $data]) {
            // The orientation goes after JFIF, which must come first when present.
            if ($exif !== null && ($index > 0 || $marker !== 0xE0)) {
                self::writeSegment($output, ...$exif);
                $exif = null;
            }

            self::writeSegment($output, $marker, $data);
        }

        if ($exif !== null) {
            self::writeSegment($output, ...$exif);
        }

        // The start of scan header was the last segment read; the image data follows as it is.
        self::copy($input, $output, $reader->remaining());
    }

    /**
     * The segments of a JPEG up to and including its first start of scan
     * (SOS), after which the compressed image data follows.
     *
     * @return iterable<array{0: int, 1: string}>
     */
    private static function jpegSegments(ByteReader $reader): iterable
    {
        if ($reader->bytes(2) !== "\xFF\xD8") {
            throw new UnreadableFile('Not a JPEG image.');
        }

        while (true) {
            if ($reader->byte() !== 0xFF) {
                throw new UnreadableFile('Unexpected data between JPEG segments.');
            }

            // Fill bytes may pad a marker.
            do {
                $marker = $reader->byte();
            } while ($marker === 0xFF);

            if ($marker === 0xD9) {
                throw new UnreadableFile('A JPEG without image data.');
            }

            if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                continue;
            }

            $length = $reader->uint16();

            if ($length < 2) {
                throw new UnreadableFile('Invalid JPEG segment length.');
            }

            yield [$marker, $reader->bytes($length - 2)];

            if ($marker === 0xDA) {
                return;
            }
        }
    }

    /**
     * @param  resource  $output
     */
    private static function writeSegment($output, int $marker, string $data): void
    {
        self::write($output, "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data);
    }

    /**
     * A TIFF block, as EXIF stores it, read for its orientation tag (0x0112)
     * in the first directory; 1 when it has none.
     *
     * @throws UnreadableFile when an offset points outside the block
     */
    private static function exifOrientation(string $tiff): int
    {
        $order = substr($tiff, 0, 2);

        if ($order !== 'II' && $order !== 'MM') {
            throw new UnreadableFile('Invalid EXIF byte order.');
        }

        $little = $order === 'II';
        $offset = Bytes::uint32($tiff, 4, $little);
        $count = Bytes::uint16($tiff, $offset, $little);

        for ($entry = 0; $entry < $count; $entry++) {
            $position = $offset + 2 + 12 * $entry;

            if (Bytes::uint16($tiff, $position, $little) === 0x0112) {
                $value = Bytes::uint16($tiff, $position + 8, $little);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /**
     * An EXIF block holding only an orientation: a big-endian TIFF header and
     * one directory with one entry.
     */
    private static function orientationExif(int $orientation): string
    {
        return "Exif\0\0MM\0\x2A" . pack('N', 8) . pack('n', 1)
            . pack('nnN', 0x0112, 3, 1) . pack('nn', $orientation, 0)
            . pack('N', 0);
    }

    /**
     * @param  resource  $output
     */
    private static function stripPng(ByteReader $reader, $output): void
    {
        if ($reader->bytes(8) !== self::PNG_SIGNATURE) {
            throw new UnreadableFile('Not a PNG image.');
        }

        self::write($output, self::PNG_SIGNATURE);

        while (true) {
            $length = $reader->uint32();
            $type = $reader->bytes(4);

            if ($length > 0x7FFFFFFF || preg_match('/^[A-Za-z]{4}$/', $type) !== 1) {
                throw new UnreadableFile('Invalid PNG chunk.');
            }

            if (in_array($type, self::PNG_DROPPED, true)) {
                $reader->skip($length + 4);

                continue;
            }

            self::write($output, pack('N', $length) . $type);
            self::copyFrom($reader, $output, $length + 4);

            if ($type === 'IEND') {
                return;
            }
        }
    }

    /**
     * @param  resource  $output
     */
    private static function stripWebp(ByteReader $reader, $output): void
    {
        $header = $reader->bytes(12);

        if (! str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WEBP') {
            throw new UnreadableFile('Not a WebP image.');
        }

        $end = 8 + Bytes::uint32($header, 4, true);

        if ($end > $reader->size) {
            throw new UnreadableFile('The WebP container is longer than the file.');
        }

        self::write($output, $header);
        $written = 4;

        while ($reader->position() < $end) {
            $type = $reader->bytes(4);
            $length = $reader->uint32(true);
            // Chunks are padded to an even size.
            $size = $length + ($length % 2);

            if ($reader->position() + $size > $end) {
                throw new UnreadableFile('Invalid WebP chunk.');
            }

            if (in_array($type, self::WEBP_DROPPED, true)) {
                $reader->skip($size);

                continue;
            }

            self::write($output, $type . pack('V', $length));

            if ($type === 'VP8X' && $size > 0) {
                // Flags: 0x08 EXIF and 0x04 XMP are no longer present.
                self::write($output, chr($reader->byte() & ~0x0C));
                self::copyFrom($reader, $output, $size - 1);
            } else {
                self::copyFrom($reader, $output, $size);
            }

            $written += 8 + $size;
        }

        fseek($output, 4);
        self::write($output, pack('V', $written));
    }

    /**
     * Copies exactly `$length` bytes from where the reader stands.
     *
     * @param  resource  $output
     */
    private static function copyFrom(ByteReader $reader, $output, int $length): void
    {
        if ($length > $reader->remaining()) {
            throw new UnreadableFile('The file ends before its structure says.');
        }

        $remaining = $length;

        while ($remaining > 0) {
            $chunk = $reader->bytes(min($remaining, 1_048_576));
            self::write($output, $chunk);
            $remaining -= strlen($chunk);
        }
    }

    /**
     * Copies `$length` bytes of `$input` from where it stands.
     *
     * @param  resource  $input
     * @param  resource  $output
     */
    private static function copy($input, $output, int $length): void
    {
        if ($length > 0 && stream_copy_to_stream($input, $output, $length) !== $length) {
            throw new RuntimeException('Could not copy the file.');
        }
    }

    /**
     * @param  resource  $output
     */
    private static function write($output, string $bytes): void
    {
        if (fwrite($output, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the file.');
        }
    }

    /**
     * @return resource
     */
    private static function open(string $path, string $mode)
    {
        $handle = fopen($path, $mode);

        if ($handle === false) {
            throw new RuntimeException(sprintf('Could not open "%s".', $path));
        }

        return $handle;
    }
}
