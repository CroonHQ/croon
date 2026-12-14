<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * One file inside a backup, as its manifest lists it: its path in the
 * archive, its size in bytes, and its SHA-256 checksum.
 */
final readonly class ArchivedFile
{
    public function __construct(
        public string $path,
        public int $size,
        public string $sha256,
    ) {}

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $path = $data['path'] ?? null;
        $size = $data['size'] ?? null;
        $sha256 = $data['sha256'] ?? null;

        return is_string($path) && is_int($size) && is_string($sha256) && preg_match('/^[0-9a-f]{64}$/D', $sha256) === 1
            ? new self($path, $size, $sha256)
            : null;
    }

    /**
     * @return array{path: string, size: int, sha256: string}
     */
    public function toArray(): array
    {
        return ['path' => $this->path, 'size' => $this->size, 'sha256' => $this->sha256];
    }
}
