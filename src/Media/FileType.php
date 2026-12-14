<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * A type of file the library accepts, as detected from a file's content:
 * the media type it is served with, the extension its name gets (the one
 * of its type, or for a file of no known type the one it was uploaded
 * with, which never reaches the disk: see `MediaFiles`), and its kind.
 */
final readonly class FileType
{
    public function __construct(
        public string $mime,
        public string $extension,
        public AssetKind $kind,
    ) {}

    public function isImage(): bool
    {
        return $this->kind === AssetKind::Image;
    }
}
