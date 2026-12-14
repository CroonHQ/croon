<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * Reads a file's bytes for the parsers of image structures, checking every
 * read against the file's size: a length or offset that points past the end
 * is an `UnreadableFile`, never a short read or a PHP error.
 */
final class ByteReader
{
    public readonly int $size;

    /**
     * @param  resource  $handle  opened for reading, at the start
     */
    public function __construct(private $handle)
    {
        $stat = fstat($handle);
        $this->size = is_array($stat) ? $stat['size'] : 0;
    }

    /** @phpstan-impure */
    public function position(): int
    {
        $position = ftell($this->handle);

        return $position === false ? throw new UnreadableFile('The file cannot be read.') : $position;
    }

    /** @phpstan-impure */
    public function remaining(): int
    {
        return $this->size - $this->position();
    }

    /** @phpstan-impure */
    public function atEnd(): bool
    {
        return $this->position() >= $this->size;
    }

    /**
     * Exactly `$length` bytes. Reads move the position, so two reads
     * never give the same answer by rule (`@phpstan-impure`).
     *
     * @phpstan-impure
     *
     * @throws UnreadableFile when the file ends first
     */
    public function bytes(int $length): string
    {
        if ($length < 0 || $length > $this->remaining()) {
            throw new UnreadableFile('The file ends before its structure says.');
        }

        if ($length === 0) {
            return '';
        }

        $bytes = fread($this->handle, $length);

        return is_string($bytes) && strlen($bytes) === $length ? $bytes : throw new UnreadableFile('The file cannot be read.');
    }

    /** @phpstan-impure */
    public function byte(): int
    {
        return ord($this->bytes(1));
    }

    /** @phpstan-impure */
    public function uint16(): int
    {
        return Bytes::uint16($this->bytes(2), 0, false);
    }

    /** @phpstan-impure */
    public function uint32(bool $littleEndian = false): int
    {
        return Bytes::uint32($this->bytes(4), 0, $littleEndian);
    }

    /**
     * Up to `$length` bytes from here, without moving.
     *
     * @phpstan-impure
     */
    public function peek(int $length): string
    {
        $position = $this->position();
        $bytes = $this->bytes(min($length, $this->remaining()));
        $this->seek($position);

        return $bytes;
    }

    /**
     * Moves `$length` bytes forward, which must stay within the file.
     */
    public function skip(int $length): void
    {
        $this->seek($this->position() + $length);
    }

    public function seek(int $position): void
    {
        if ($position < 0 || $position > $this->size || fseek($this->handle, $position) !== 0) {
            throw new UnreadableFile('The file ends before its structure says.');
        }
    }

    /**
     * Moves past compressed JPEG image data to the next marker: a 0xFF byte
     * followed by one that is not a stuffed zero, a restart marker, or more
     * fill. Leaves the position on that 0xFF, or at the end of the file.
     */
    public function skipEntropyData(): void
    {
        while (! $this->atEnd()) {
            $start = $this->position();
            $block = (string) fread($this->handle, 65_536);
            // One more byte, so a marker split between two blocks is seen whole.
            $data = $block . (string) fread($this->handle, 1);
            $offset = 0;

            while (($found = strpos($data, "\xFF", $offset)) !== false && $found < strlen($block)) {
                if (! isset($data[$found + 1])) {
                    $this->seek($this->size);

                    return;
                }

                $code = ord($data[$found + 1]);

                if ($code !== 0x00 && $code !== 0xFF && ($code < 0xD0 || $code > 0xD7)) {
                    $this->seek($start + $found);

                    return;
                }

                $offset = $found + 1;
            }

            $this->seek($start + strlen($block));
        }
    }
}
