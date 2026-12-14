<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * The reduced copy of an image too large for the server to process, made by
 * the browser that uploaded it: what its derived sizes are made from, while
 * the untouched original stays what the asset serves. A JPEG or a PNG, the
 * right way up.
 */
final readonly class WorkingCopy
{
    public function __construct(
        public int $width,
        public int $height,
        public string $mime,
    ) {}

    public function extension(): string
    {
        return $this->mime === 'image/png' ? 'png' : 'jpg';
    }
}
