<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * An entry of a ZIP archive's central directory, as `ZipReader` reads it:
 * its name, CRC-32, sizes, compression method (0 is stored), and where
 * its local header starts.
 */
final readonly class ZipEntry
{
    public function __construct(
        public string $name,
        public int $crc,
        public int $compressedSize,
        public int $size,
        public int $method,
        public int $offset,
    ) {}
}
