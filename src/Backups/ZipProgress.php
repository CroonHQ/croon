<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * How far an archive being written got at the end of the last saved batch:
 * the bytes of the archive and of its central directory, kept apart until
 * the archive is finished, and the entries written. A batch that failed
 * after writing more is undone by cutting both files back to these sizes.
 */
final readonly class ZipProgress
{
    public function __construct(
        public int $archiveBytes = 0,
        public int $directoryBytes = 0,
        public int $entries = 0,
    ) {}

    /**
     * @param  array<mixed>  $data  as `toArray()` wrote it, or anything else for a new archive
     */
    public static function fromArray(array $data): self
    {
        $number = static fn(string $key): int => is_int($data[$key] ?? null) && $data[$key] >= 0 ? $data[$key] : 0;

        return new self($number('archiveBytes'), $number('directoryBytes'), $number('entries'));
    }

    /**
     * @return array{archiveBytes: int, directoryBytes: int, entries: int}
     */
    public function toArray(): array
    {
        return ['archiveBytes' => $this->archiveBytes, 'directoryBytes' => $this->directoryBytes, 'entries' => $this->entries];
    }
}
