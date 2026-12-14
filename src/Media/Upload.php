<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * A file being uploaded in chunks: its name and announced size, how many
 * bytes have arrived, who started it, the only actor who may continue or
 * use it, and what it is for (`purpose`): a file of the media library, an
 * export package or a backup, which may be larger and never become an asset, or the
 * JSON values of a record, which `records.create` and `records.update`
 * read instead of values sent inline.
 */
final readonly class Upload
{
    public const string ID_PATTERN = '[0-9a-f]{32}';

    /** A file for the media library, within the project's upload limit. */
    public const string MEDIA = 'media';

    /** An export package to import, as large as packages are. */
    public const string PACKAGE = 'package';

    /** A backup to restore, as large as packages are. */
    public const string BACKUP = 'backup';

    /** The values of a record, as JSON, for a content operation to read. */
    public const string VALUES = 'values';

    public function __construct(
        public string $id,
        public string $name,
        public int $size,
        public int $received,
        public string $actorId,
        public string $purpose = self::MEDIA,
    ) {}

    public function isComplete(): bool
    {
        return $this->received === $this->size;
    }

    /**
     * @return array{id: string, name: string, size: int, received: int}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'size' => $this->size, 'received' => $this->received];
    }
}
