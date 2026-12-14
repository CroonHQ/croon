<?php

declare(strict_types=1);

namespace Croon\Operations\Uploads;

/**
 * Validated input of `uploads.start`: the name and the size in bytes of
 * the file that will arrive, and what it is for (`Upload::MEDIA` or
 * `Upload::VALUES`).
 */
final readonly class StartUploadInput
{
    public function __construct(
        public string $name,
        public int $size,
        public string $purpose,
    ) {}
}
