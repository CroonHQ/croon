<?php

declare(strict_types=1);

namespace Croon\Backups;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Writes a ZIP archive by appending to it, one batch at a time, so a backup
 * of any size is built within shared hosting's time limits: each batch
 * adds files at the end and nothing already written is copied again.
 * (`ZipArchive` rewrites the whole archive every time it is closed after a
 * change, which a large media folder could not afford, and it needs the
 * `zip` extension.)
 *
 * Files are stored without compression: media is compressed already, and
 * every ZIP reader opens stored entries. Each entry's central directory
 * record waits in a file beside the archive (`.directory`) until
 * `finish()` appends it with the end records. ZIP64 records are written
 * where a size, an offset, or the number of entries needs them. Names are
 * UTF-8 (flag bit 11).
 *
 * Mutable by design: it holds the open files and how far they got.
 */
final class ZipWriter
{
    /** The largest value of a 32-bit field; larger values need ZIP64. */
    private const int MAX_32 = 0xFFFFFFFF;

    /** The largest value of a 16-bit field. */
    private const int MAX_16 = 0xFFFF;

    private const int CHUNK = 1_048_576;

    /** Flag bit 11: names are UTF-8. */
    private const int UTF8 = 0x0800;

    /** Made by Unix (3) with ZIP 4.5 (45), so readers keep the permissions below. */
    private const int MADE_BY = (3 << 8) | 45;

    /** A regular file readable by everyone (`0100644`), in the upper half. */
    private const int FILE_ATTRIBUTES = 0o100644 << 16;

    /**
     * @param  resource  $archive
     * @param  resource  $directory
     */
    private function __construct(
        private $archive,
        private $directory,
        private int $archiveBytes,
        private int $directoryBytes,
        private int $entries,
    ) {}

    /**
     * Opens the archive at `$path` to append to it from `$from`, cutting off
     * whatever a failed batch wrote after that point.
     *
     * @throws BackupFailed
     */
    public static function open(string $path, ZipProgress $from): self
    {
        $archive = WorkFile::open($path, $from->archiveBytes);
        $directory = WorkFile::open($path . '.directory', $from->directoryBytes);

        return new self($archive, $directory, $from->archiveBytes, $from->directoryBytes, $from->entries);
    }

    public function progress(): ZipProgress
    {
        return new ZipProgress($this->archiveBytes, $this->directoryBytes, $this->entries);
    }

    /**
     * Adds the file at `$source` as `$name`.
     *
     * @throws BackupFailed
     */
    public function addFile(string $name, string $source): ArchivedFile
    {
        $size = @filesize($source);
        $stream = @fopen($source, 'rb');

        if ($size === false || $stream === false) {
            throw new BackupFailed('write_failed', sprintf('Could not read "%s".', $source));
        }

        try {
            return $this->add($name, $stream, $size, (int) @filemtime($source));
        } finally {
            fclose($stream);
        }
    }

    /**
     * Adds `$contents` as `$name`, dated `$modified` (a Unix time).
     *
     * @throws BackupFailed
     */
    public function addString(string $name, string $contents, int $modified): ArchivedFile
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw new BackupFailed('write_failed', 'Could not buffer an archive entry.');
        }

        try {
            fwrite($stream, $contents);
            rewind($stream);

            return $this->add($name, $stream, strlen($contents), $modified);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Appends the central directory and the end records, which make the
     * archive complete, and closes it. The `.directory` file stays until
     * the caller removes it, so a finish that fails later can run again.
     *
     * @throws BackupFailed
     */
    public function finish(): void
    {
        $directoryOffset = $this->archiveBytes;
        rewind($this->directory);

        while (! feof($this->directory)) {
            $chunk = fread($this->directory, self::CHUNK);

            if ($chunk === false) {
                throw new BackupFailed('write_failed', 'Could not read the central directory.');
            }

            $this->write($chunk);
        }

        $directorySize = $this->archiveBytes - $directoryOffset;
        $zip64 = $this->entries >= self::MAX_16 || $directorySize >= self::MAX_32 || $directoryOffset >= self::MAX_32;

        if ($zip64) {
            $recordOffset = $this->archiveBytes;
            // Its size counts what follows the size field: 44 bytes without extensible data.
            $this->write(pack('VPvvVVPPPP', 0x06064B50, 44, self::MADE_BY, 45, 0, 0, $this->entries, $this->entries, $directorySize, $directoryOffset));
            $this->write(pack('VVPV', 0x07064B50, 0, $recordOffset, 1));
        }

        $this->write(pack(
            'VvvvvVVv',
            0x06054B50,
            0,
            0,
            min($this->entries, self::MAX_16),
            min($this->entries, self::MAX_16),
            min($directorySize, self::MAX_32),
            min($directoryOffset, self::MAX_32),
            0,
        ));
        $this->close();
    }

    public function close(): void
    {
        if (is_resource($this->archive)) {
            fflush($this->archive);
            fclose($this->archive);
        }

        if (is_resource($this->directory)) {
            fflush($this->directory);
            fclose($this->directory);
        }
    }

    /**
     * Writes a local header, copies the data while hashing it, then fills
     * in the header's checksum and sizes, known only once the data is read.
     *
     * @param  resource  $stream
     *
     * @throws BackupFailed
     */
    private function add(string $name, $stream, int $size, int $modified): ArchivedFile
    {
        $offset = $this->archiveBytes;
        // A file that grows past 4 GB while it is copied is refused below.
        $zip64 = $size >= self::MAX_32;
        [$time, $date] = self::dosTime($modified);
        $extra = $zip64 ? pack('vvPP', 0x0001, 16, 0, 0) : '';
        $this->write(pack('VvvvvvVVVvv', 0x04034B50, $zip64 ? 45 : 20, self::UTF8, 0, $time, $date, 0, 0, 0, strlen($name), strlen($extra)) . $name . $extra);

        $crc = hash_init('crc32b');
        $sha256 = hash_init('sha256');
        $copied = 0;

        while (! feof($stream)) {
            $chunk = fread($stream, self::CHUNK);

            if ($chunk === false) {
                throw new BackupFailed('write_failed', sprintf('Could not read "%s".', $name));
            }

            hash_update($crc, $chunk);
            hash_update($sha256, $chunk);
            $this->write($chunk);
            $copied += strlen($chunk);
        }

        if (! $zip64 && $copied >= self::MAX_32) {
            throw new BackupFailed('write_failed', sprintf('"%s" grew past 4 GB while it was copied.', $name));
        }

        $checksum = (int) hexdec(hash_final($crc));
        $this->patch($offset + 14, pack('VVV', $checksum, $zip64 ? self::MAX_32 : $copied, $zip64 ? self::MAX_32 : $copied));

        if ($zip64) {
            $this->patch($offset + 30 + strlen($name) + 4, pack('PP', $copied, $copied));
        }

        $this->record($name, $checksum, $copied, $offset, $time, $date);

        return new ArchivedFile($name, $copied, hash_final($sha256));
    }

    /**
     * Adds the entry's central directory record to the waiting directory.
     */
    private function record(string $name, int $checksum, int $size, int $offset, int $time, int $date): void
    {
        $extra = ($size >= self::MAX_32 ? pack('PP', $size, $size) : '') . ($offset >= self::MAX_32 ? pack('P', $offset) : '');
        $extra = $extra === '' ? '' : pack('vv', 0x0001, strlen($extra)) . $extra;
        $record = pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014B50,
            self::MADE_BY,
            $extra === '' ? 20 : 45,
            self::UTF8,
            0,
            $time,
            $date,
            $checksum,
            min($size, self::MAX_32),
            min($size, self::MAX_32),
            strlen($name),
            strlen($extra),
            0,
            0,
            0,
            self::FILE_ATTRIBUTES,
            min($offset, self::MAX_32),
        ) . $name . $extra;

        if (fwrite($this->directory, $record) !== strlen($record)) {
            throw new BackupFailed('write_failed', 'Could not write the central directory.');
        }

        $this->directoryBytes += strlen($record);
        $this->entries++;
    }

    private function write(string $bytes): void
    {
        if ($bytes !== '' && fwrite($this->archive, $bytes) !== strlen($bytes)) {
            throw new BackupFailed('write_failed', 'Could not write the archive; the disk may be full.');
        }

        $this->archiveBytes += strlen($bytes);
    }

    /**
     * Overwrites bytes already written at `$position`, then returns to the end.
     */
    private function patch(int $position, string $bytes): void
    {
        if (fseek($this->archive, $position) !== 0 || fwrite($this->archive, $bytes) !== strlen($bytes) || fseek($this->archive, 0, SEEK_END) !== 0) {
            throw new BackupFailed('write_failed', 'Could not complete an archive entry.');
        }
    }

    /**
     * The MS-DOS time and date of a Unix time, in UTC, which ZIP entries
     * store; times before 1980 read as its first day.
     *
     * @return array{int, int}
     */
    private static function dosTime(int $timestamp): array
    {
        $moment = (new DateTimeImmutable('@' . max($timestamp, 315_532_800)))->setTimezone(new DateTimeZone('UTC'));
        [$year, $month, $day, $hour, $minute, $second] = array_map(intval(...), explode(' ', $moment->format('Y n j G i s')));

        return [($hour << 11) | ($minute << 5) | intdiv($second, 2), (($year - 1980) << 9) | ($month << 5) | $day];
    }
}
