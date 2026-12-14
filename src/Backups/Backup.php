<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * A finished backup in `storage/backups/`: its file name, the job that made
 * it, when, its size, the database driver it copies, whether it holds the
 * media library, how many files each part holds, how many models and records
 * (`content`) and why it was made (both null for backups made before they
 * were kept), when it was uploaded here, if it was, and whether another
 * installation made it, and the outcome of its last verification, if any.
 * Kept beside the archive as `{file}.json`, so listing backups never opens
 * them.
 */
final readonly class Backup
{
    /**
     * @param  array{schema: int, project: int, private: int, media: int}  $counts
     */
    public function __construct(
        public string $file,
        public string $job,
        public string $createdAt,
        public int $bytes,
        public string $driver,
        public bool $media,
        public array $counts,
        public ?BackupReason $reason = null,
        public ?string $verifiedAt = null,
        public ?bool $valid = null,
        public ?ContentCount $content = null,
        public ?string $uploadedAt = null,
        public bool $otherInstallation = false,
    ) {}

    /**
     * A backup uploaded to the installation `$installationId`, as its
     * manifest describes it, named `$file` here.
     */
    public static function uploaded(string $file, string $job, BackupManifest $manifest, int $bytes, string $at, string $installationId): self
    {
        return new self($file, $job, $manifest->createdAt, $bytes, $manifest->driver, $manifest->media, $manifest->counts(), $manifest->reason, content: $manifest->content, uploadedAt: $at, otherInstallation: $manifest->installationId !== $installationId);
    }

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $counts = is_array($data['counts'] ?? null) ? $data['counts'] : [];
        $count = static fn(string $part): int => is_int($counts[$part] ?? null) ? $counts[$part] : 0;
        $verification = is_array($data['verification'] ?? null) ? $data['verification'] : [];
        $verifiedAt = $verification['at'] ?? null;
        $valid = $verification['valid'] ?? null;
        $uploadedAt = $data['uploadedAt'] ?? null;

        if (! is_string($data['file'] ?? null) || ! is_string($data['job'] ?? null) || ! is_string($data['createdAt'] ?? null) || ! is_int($data['bytes'] ?? null) || ! is_string($data['driver'] ?? null)) {
            return null;
        }

        return new self(
            $data['file'],
            $data['job'],
            $data['createdAt'],
            $data['bytes'],
            $data['driver'],
            ($data['media'] ?? null) === true,
            ['schema' => $count('schema'), 'project' => $count('project'), 'private' => $count('private'), 'media' => $count('media')],
            BackupReason::fromArray($data['reason'] ?? null),
            is_string($verifiedAt) ? $verifiedAt : null,
            is_bool($valid) ? $valid : null,
            ContentCount::fromArray($data['content'] ?? null),
            is_string($uploadedAt) ? $uploadedAt : null,
            ($data['otherInstallation'] ?? null) === true,
        );
    }

    public function verified(string $at, bool $valid): self
    {
        return new self($this->file, $this->job, $this->createdAt, $this->bytes, $this->driver, $this->media, $this->counts, $this->reason, $at, $valid, $this->content, $this->uploadedAt, $this->otherInstallation);
    }

    /**
     * When it came to this server: what decides which backups are the
     * oldest, so an old one just uploaded is not the next deleted.
     */
    public function keptSince(): string
    {
        return $this->uploadedAt ?? $this->createdAt;
    }

    /**
     * @return array{file: string, job: string, createdAt: string, bytes: int, driver: string, media: bool, counts: array{schema: int, project: int, private: int, media: int}, content: array{models: int, records: int}|null, reason: array{kind: string, changes?: int}|null, uploadedAt: string|null, otherInstallation: bool, verification: array{at: string, valid: bool}|null}
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'job' => $this->job,
            'createdAt' => $this->createdAt,
            'bytes' => $this->bytes,
            'driver' => $this->driver,
            'media' => $this->media,
            'counts' => $this->counts,
            'content' => $this->content?->toArray(),
            'reason' => $this->reason?->toArray(),
            'uploadedAt' => $this->uploadedAt,
            'otherInstallation' => $this->otherInstallation,
            'verification' => $this->verifiedAt === null || $this->valid === null ? null : ['at' => $this->verifiedAt, 'valid' => $this->valid],
        ];
    }
}
