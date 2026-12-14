<?php

declare(strict_types=1);

namespace Croon\Media;

use ArithmeticError;
use ValueError;

/**
 * Walks the structure of an image file and returns the bytes a stored copy
 * keeps outside its compressed pixels: headers, tables, colour profiles,
 * the metadata `MetadataStripper` keeps, and what follows the image's end
 * (the boxes of an appended video without their media data, as in motion
 * photos, or else its first 64 KB). Those are where a polyglot most easily
 * hides markup or code; compressed pixels look random, and scanning them
 * would refuse ordinary photos by chance. Metadata the stripper removes is
 * left out too, since it is never stored. The scan is best effort (see
 * `FileTypes`): the server's rules for `media/` are the real protection.
 * Files are read in a stream; no part of more than 1 MB is held in memory.
 *
 * Every length and offset is checked against the file, so a damaged or
 * crafted structure is an `UnreadableFile`, never a PHP error. Regions are
 * returned as they sit in the file, joined by a NUL byte where pixel data
 * or removed metadata separates them, so markup is only found where its
 * bytes are really next to each other.
 */
final readonly class ImageStructure
{
    private const string GAP = "\0";

    /** How much of a trailer that is not media boxes is scanned, in bytes. */
    private const int TRAILER_SCAN = 65_536;

    /** How much of one box other than media data is scanned, in bytes. */
    private const int BOX_SCAN = 1_048_576;

    /** WebP chunks that hold image data. */
    private const array WEBP_PIXELS = ['VP8 ', 'VP8L', 'ALPH', 'ANMF'];

    /**
     * @throws UnreadableFile
     */
    public function keptBytes(string $path, string $mime): string
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new UnreadableFile('The file cannot be read.');
        }

        try {
            $reader = new ByteReader($handle);

            return match ($mime) {
                'image/jpeg' => self::jpeg($reader),
                'image/png' => self::png($reader),
                'image/gif' => self::gif($reader),
                'image/webp' => self::webp($reader),
                'image/avif' => self::isoMedia($reader),
                default => throw new UnreadableFile('Not an image.'),
            };
        } catch (ValueError|ArithmeticError $error) {
            throw new UnreadableFile('The file\'s structure cannot be read.', previous: $error);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Segments up to each start of scan, the tables between progressive
     * scans, and what follows the end of the image; an image appended after
     * it (such as the gain map of an HDR photo) is walked the same way.
     */
    private static function jpeg(ByteReader $reader): string
    {
        if ($reader->bytes(2) !== "\xFF\xD8") {
            throw new UnreadableFile('Not a JPEG image.');
        }

        $kept = '';

        while (! $reader->atEnd()) {
            if ($reader->byte() !== 0xFF) {
                throw new UnreadableFile('Unexpected data between JPEG segments.');
            }

            do {
                $marker = $reader->byte();
            } while ($marker === 0xFF);

            if ($marker === 0xD9) {
                if ($reader->peek(2) !== "\xFF\xD8") {
                    return $kept . self::trailer($reader);
                }

                // Another image follows (such as the gain map of an HDR photo): walk it from its start.
                $reader->skip(2);

                continue;
            }

            if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                continue;
            }

            $length = $reader->uint16();

            if ($length < 2) {
                throw new UnreadableFile('Invalid JPEG segment length.');
            }

            $segment = $reader->bytes($length - 2);
            $kept .= MetadataStripper::dropsJpegSegment($marker, $segment)
                ? self::GAP
                : "\xFF" . chr($marker) . pack('n', $length) . $segment;

            if ($marker === 0xDA) {
                $reader->skipEntropyData();
                $kept .= self::GAP;
            }
        }

        // A JPEG cut after its last scan, without an end marker, still shows.
        return $kept;
    }

    /**
     * Every chunk but image data (`IDAT`) and removed metadata, whole, and
     * what follows `IEND`.
     */
    private static function png(ByteReader $reader): string
    {
        if ($reader->bytes(8) !== "\x89PNG\r\n\x1A\n") {
            throw new UnreadableFile('Not a PNG image.');
        }

        $kept = '';

        while (true) {
            $start = $reader->position();
            $length = $reader->uint32();
            $type = $reader->bytes(4);

            if ($length > 0x7FFFFFFF || preg_match('/^[A-Za-z]{4}$/', $type) !== 1) {
                throw new UnreadableFile('Invalid PNG chunk.');
            }

            if ($type === 'IDAT' || in_array($type, MetadataStripper::PNG_DROPPED, true)) {
                $reader->skip($length + 4);
                $kept .= self::GAP;
            } else {
                $reader->seek($start);
                $kept .= $reader->bytes($length + 12);
            }

            if ($type === 'IEND') {
                return $kept . self::trailer($reader);
            }
        }
    }

    /**
     * Headers, extensions (comments, application data), and what follows
     * the trailer; colour tables and image data are skipped.
     */
    private static function gif(ByteReader $reader): string
    {
        $header = $reader->bytes(13);

        if (! in_array(substr($header, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            throw new UnreadableFile('Not a GIF image.');
        }

        $flags = ord($header[10]);
        $reader->skip(($flags & 0x80) !== 0 ? 3 * 2 ** (($flags & 0x07) + 1) : 0);
        $kept = $header;

        while (true) {
            $block = $reader->byte();

            if ($block === 0x3B) {
                return $kept . self::trailer($reader);
            }

            if ($block === 0x21) {
                $kept .= self::GAP . chr($reader->byte()) . self::subBlocks($reader, true);
            } elseif ($block === 0x2C) {
                $descriptor = $reader->bytes(9);
                $local = ord($descriptor[8]);
                $reader->skip(($local & 0x80) !== 0 ? 3 * 2 ** (($local & 0x07) + 1) : 0);
                $reader->byte();
                self::subBlocks($reader, false);
                $kept .= self::GAP;
            } else {
                throw new UnreadableFile('Unexpected GIF block.');
            }
        }
    }

    /**
     * GIF data sub-blocks, read when `$keep` and skipped otherwise.
     */
    private static function subBlocks(ByteReader $reader, bool $keep): string
    {
        $data = '';

        while (($size = $reader->byte()) !== 0) {
            if ($keep) {
                $data .= $reader->bytes($size);
            } else {
                $reader->skip($size);
            }
        }

        return $data;
    }

    /**
     * Chunks other than image data and removed metadata, and what follows
     * the RIFF container.
     */
    private static function webp(ByteReader $reader): string
    {
        $header = $reader->bytes(12);

        if (! str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WEBP') {
            throw new UnreadableFile('Not a WebP image.');
        }

        $end = 8 + Bytes::uint32($header, 4, true);

        if ($end > $reader->size) {
            throw new UnreadableFile('The WebP container is longer than the file.');
        }

        $kept = $header;

        while ($reader->position() < $end) {
            $start = $reader->position();
            $type = $reader->bytes(4);
            $length = $reader->uint32(true);
            $size = $length + ($length % 2);

            if ($start + 8 + $size > $end) {
                throw new UnreadableFile('Invalid WebP chunk.');
            }

            if (in_array($type, self::WEBP_PIXELS, true) || in_array($type, MetadataStripper::WEBP_DROPPED, true)) {
                $reader->skip($size);
                $kept .= self::GAP;
            } else {
                $kept .= $type . pack('V', $length) . $reader->bytes($size);
            }
        }

        $reader->seek($end);

        return $kept . self::trailer($reader);
    }

    /**
     * What follows the end of an image, read in a stream: a video appended
     * as phones do for motion photos (ISO media boxes, walked without their
     * media data), or else only its first 64 KB, so a large trailer never
     * loads into memory.
     */
    private static function trailer(ByteReader $reader): string
    {
        if ($reader->atEnd()) {
            return '';
        }

        $kept = self::GAP . (self::nextIsBox($reader) ? self::boxes($reader, false) : '');

        return $reader->atEnd() ? $kept : $kept . self::GAP . $reader->bytes(min(self::TRAILER_SCAN, $reader->remaining()));
    }

    /**
     * Whether an ISO media box starts here: a size that fits the file and a
     * four-character type.
     */
    private static function nextIsBox(ByteReader $reader): bool
    {
        $header = $reader->peek(8);

        if (strlen($header) < 8 || preg_match('/^[A-Za-z0-9 ]{4}$/', substr($header, 4)) !== 1) {
            return false;
        }

        $size = Bytes::uint32($header, 0, false);

        return $size === 1 || $size === 0 || ($size >= 8 && $size <= $reader->remaining());
    }

    /**
     * ISO media boxes from here, with their media data (`mdat`) skipped and
     * at most 1 MB of any other box kept. `$strict` refuses anything that is
     * not a box; otherwise the walk stops there.
     */
    private static function boxes(ByteReader $reader, bool $strict): string
    {
        $kept = '';

        while (! $reader->atEnd()) {
            if (! $strict && ! self::nextIsBox($reader)) {
                return $kept;
            }

            $start = $reader->position();
            $size = $reader->uint32();
            $type = $reader->bytes(4);

            if ($size === 1) {
                $size = $reader->uint32() * 4_294_967_296 + $reader->uint32();
            } elseif ($size === 0) {
                $size = $reader->size - $start;
            }

            $body = $size - ($reader->position() - $start);

            if ($body < 0 || $start + $size > $reader->size) {
                throw new UnreadableFile('Invalid box.');
            }

            if ($type !== 'mdat') {
                $reader->seek($start);
                $kept .= $reader->bytes(min($size, self::BOX_SCAN));
            }

            $reader->seek($start + $size);
            $kept .= self::GAP;
        }

        return $kept;
    }

    /**
     * Top-level boxes of an ISO media file (AVIF) but the media data
     * (`mdat`).
     */
    private static function isoMedia(ByteReader $reader): string
    {
        return self::boxes($reader, true);
    }

}
