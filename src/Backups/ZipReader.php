<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * Reads the archives `ZipWriter` writes, without the `zip` extension: the
 * central directory (with ZIP64 records) and the data of stored entries,
 * in chunks, so a verification reads files of any size within its memory.
 * Compressed entries are listed but not read: Croon never writes them.
 *
 * Mutable by design: it holds the open file.
 */
final class ZipReader
{
    private const int CHUNK = 1_048_576;

    /** The end record (22 bytes) with the longest comment a ZIP may have. */
    private const int END_SEARCH = 22 + 0xFFFF;

    /**
     * @param  resource  $file
     * @param  array<string, ZipEntry>  $entries
     */
    private function __construct(
        private $file,
        private readonly array $entries,
    ) {}

    /**
     * @throws BackupFailed `unreadable` when the file is not a complete ZIP archive
     */
    public static function open(string $path): self
    {
        $file = @fopen($path, 'rb');
        $size = @filesize($path);

        if ($file === false || $size === false) {
            throw new BackupFailed('unreadable', sprintf('Could not open "%s".', basename($path)));
        }

        try {
            [$count, $directorySize, $directoryOffset] = self::endRecord($file, $size);
            $directory = self::readAt($file, $directoryOffset, $directorySize);

            return new self($file, self::parseDirectory($directory, $count));
        } catch (BackupFailed $exception) {
            fclose($file);

            throw $exception;
        }
    }

    /**
     * Entries by name, in the order of the central directory.
     *
     * @return array<string, ZipEntry>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Passes the data of a stored entry to `$chunk`, piece by piece.
     *
     * @param  callable(string): void  $chunk
     *
     * @throws BackupFailed `unreadable`
     */
    public function read(ZipEntry $entry, callable $chunk): void
    {
        if ($entry->method !== 0) {
            throw new BackupFailed('unreadable', sprintf('"%s" is compressed; backups store files as they are.', $entry->name));
        }

        $header = self::fields('Vsignature/x22/vname/vextra', self::readAt($this->file, $entry->offset, 30));

        if ($header['signature'] !== 0x04034B50) {
            throw new BackupFailed('unreadable', sprintf('The local header of "%s" is missing.', $entry->name));
        }

        $position = $entry->offset + 30 + $header['name'] + $header['extra'];
        $left = $entry->compressedSize;

        while ($left > 0) {
            $piece = self::readAt($this->file, $position, min($left, self::CHUNK));
            $chunk($piece);
            $position += strlen($piece);
            $left -= strlen($piece);
        }
    }

    /**
     * Up to `$length` bytes of a stored entry's data from `$from`, fewer
     * at its end, so a reader can go through a large entry a part at a time
     * (the lines of a package's JSON Lines files).
     *
     * @throws BackupFailed `unreadable`
     */
    public function readPart(ZipEntry $entry, int $from, int $length): string
    {
        if ($entry->method !== 0) {
            throw new BackupFailed('unreadable', sprintf('"%s" is compressed; Croon stores files as they are.', $entry->name));
        }

        $header = self::fields('Vsignature/x22/vname/vextra', self::readAt($this->file, $entry->offset, 30));

        if ($header['signature'] !== 0x04034B50) {
            throw new BackupFailed('unreadable', sprintf('The local header of "%s" is missing.', $entry->name));
        }

        $from = max(0, $from);

        return self::readAt($this->file, $entry->offset + 30 + $header['name'] + $header['extra'] + $from, max(0, min($length, $entry->compressedSize - $from)));
    }

    /**
     * The whole data of a stored entry, for small ones such as the manifest.
     *
     * @throws BackupFailed `unreadable`
     */
    public function contents(ZipEntry $entry): string
    {
        $contents = '';
        $this->read($entry, static function (string $chunk) use (&$contents): void {
            $contents .= $chunk;
        });

        return $contents;
    }

    public function close(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }

    /**
     * The number of entries, and the size and offset of the central
     * directory, from the end record or its ZIP64 counterpart.
     *
     * @param  resource  $file
     * @return array{int, int, int}
     *
     * @throws BackupFailed
     */
    private static function endRecord($file, int $size): array
    {
        $tailLength = min($size, self::END_SEARCH);
        $tail = self::readAt($file, $size - $tailLength, $tailLength);
        $position = strrpos($tail, "PK\x05\x06");

        if ($position === false || strlen($tail) - $position < 22) {
            throw new BackupFailed('unreadable', 'The archive has no end record: it is incomplete.');
        }

        $end = self::fields('x10/ventries/VdirectorySize/VdirectoryOffset', substr($tail, $position, 22));
        [$count, $directorySize, $directoryOffset] = [$end['entries'], $end['directorySize'], $end['directoryOffset']];
        $locatorAt = $size - $tailLength + $position - 20;

        if ($locatorAt >= 0 && self::readAt($file, $locatorAt, 4) === "PK\x06\x07") {
            $locator = self::fields('x8/PrecordOffset', self::readAt($file, $locatorAt, 20));
            $record = self::fields('Vsignature/x28/Pentries/PdirectorySize/PdirectoryOffset', self::readAt($file, $locator['recordOffset'], 56));

            if ($record['signature'] !== 0x06064B50) {
                throw new BackupFailed('unreadable', 'The ZIP64 end record is missing.');
            }

            [$count, $directorySize, $directoryOffset] = [$record['entries'], $record['directorySize'], $record['directoryOffset']];
        }

        if ($directoryOffset + $directorySize > $size) {
            throw new BackupFailed('unreadable', 'The central directory lies outside the archive.');
        }

        return [$count, $directorySize, $directoryOffset];
    }

    /**
     * @return array<string, ZipEntry>
     *
     * @throws BackupFailed
     */
    private static function parseDirectory(string $directory, int $count): array
    {
        $entries = [];
        $position = 0;

        for ($index = 0; $index < $count; $index++) {
            $record = self::fields('Vsignature/x6/vmethod/x4/Vcrc/VcompressedSize/Vsize/vname/vextra/vcomment/x8/Voffset', substr($directory, $position, 46));

            if ($record['signature'] !== 0x02014B50) {
                throw new BackupFailed('unreadable', 'The central directory is damaged.');
            }

            $name = substr($directory, $position + 46, $record['name']);
            $extra = substr($directory, $position + 46 + $record['name'], $record['extra']);
            [$size, $compressedSize, $offset] = self::zip64Sizes($extra, $record['size'], $record['compressedSize'], $record['offset']);
            $entries[$name] = new ZipEntry($name, $record['crc'], $compressedSize, $size, $record['method'], $offset);
            $position += 46 + $record['name'] + $record['extra'] + $record['comment'];
        }

        return $entries;
    }

    /**
     * The size, compressed size, and offset of an entry, taking each one
     * whose 32-bit field is full from the ZIP64 extra field, in that order.
     *
     * @return array{int, int, int}
     */
    private static function zip64Sizes(string $extra, int $size, int $compressedSize, int $offset): array
    {
        $values = [$size, $compressedSize, $offset];

        while (strlen($extra) >= 4) {
            $header = self::fields('vid/vlength', $extra);
            $data = substr($extra, 4, $header['length']);
            $extra = substr($extra, 4 + $header['length']);

            if ($header['id'] !== 0x0001) {
                continue;
            }

            foreach ($values as $index => $value) {
                if ($value === 0xFFFFFFFF && strlen($data) >= 8) {
                    $values[$index] = self::fields('Pvalue', $data)['value'];
                    $data = substr($data, 8);
                }
            }
        }

        return $values;
    }

    /**
     * @param  resource  $file
     *
     * @throws BackupFailed
     */
    private static function readAt($file, int $position, int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        $bytes = fseek($file, $position) === 0 ? fread($file, $length) : false;

        if ($bytes === false || strlen($bytes) !== $length) {
            throw new BackupFailed('unreadable', 'The archive ends before its data does.');
        }

        return $bytes;
    }

    /**
     * Unpacks little-endian numbers of a record, by the names `$format`
     * gives them.
     *
     * @return array<string, int>
     *
     * @throws BackupFailed when `$bytes` are too few
     */
    private static function fields(string $format, string $bytes): array
    {
        $values = @unpack($format, $bytes);

        if ($values === false) {
            throw new BackupFailed('unreadable', 'The archive is damaged.');
        }

        $fields = [];

        foreach ($values as $name => $value) {
            $fields[(string) $name] = is_int($value) ? $value : 0;
        }

        return $fields;
    }
}
