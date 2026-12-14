<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * A file kept with `PrivateFiles`: its ID, the name and type it was kept
 * with, its size, and where it is on disk, to read or send. Part of the
 * extension contract (see https://croon.dev/docs/extensions).
 */
final readonly class PrivateFile
{
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public int $size,
        public string $path,
    ) {}
}
