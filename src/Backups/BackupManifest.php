<?php

declare(strict_types=1);

namespace Croon\Backups;

use JsonException;

/**
 * `manifest.json`, the last entry of every backup: which Croon made it
 * and when, for which installation, the database it copies (driver, table
 * prefix, file), whether it holds the media library (`media`; in older
 * backups only how many of its files, in `contents`, tell), why it was made
 * (`reason`, see `BackupReason`), how many models and records it holds
 * (`content`; both absent from older backups), every other entry
 * with its size and SHA-256 checksum, so a backup can be verified before
 * it is restored, and the files left out (`skipped`: `missing` when
 * deleted while the backup was made, `name_encoding` for a name that is
 * not UTF-8, written URL-encoded). Verification reads only the entries.
 */
final readonly class BackupManifest
{
    public const string FILE = 'manifest.json';

    public const int FORMAT = 1;

    /**
     * @param  list<ArchivedFile>  $files
     * @param  list<array{path: string, reason: string}>  $skipped  files left out, with why
     */
    public function __construct(
        public string $version,
        public string $createdAt,
        public string $installationId,
        public string $driver,
        public string $prefix,
        public string $database,
        public bool $media,
        public array $files,
        public array $skipped = [],
        public ?BackupReason $reason = null,
        public ?ContentCount $content = null,
    ) {}

    /**
     * @throws BackupFailed `backup_newer` when its format is newer than this Croon's; `unreadable` when it is not a manifest of this format
     */
    public static function parse(string $json): self
    {
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new BackupFailed('unreadable', 'The manifest is not JSON.', $exception);
        }

        $format = is_array($data) ? $data['format'] ?? null : null;

        if (is_int($format) && $format > self::FORMAT) {
            throw new BackupFailed('backup_newer', 'The backup was made by a newer Croon.');
        }

        $database = is_array($data) && is_array($data['database'] ?? null) ? $data['database'] : [];
        $contents = is_array($data) && is_array($data['contents'] ?? null) ? $data['contents'] : [];
        $text = static fn(mixed $value): ?string => is_string($value) ? $value : null;
        $files = [];
        $valid = $format === self::FORMAT;

        foreach (is_array($data) && is_array($data['files'] ?? null) ? $data['files'] : [] as $file) {
            $listed = is_array($file) ? ArchivedFile::fromArray($file) : null;
            $valid = $valid && $listed !== null;

            if ($listed !== null) {
                $files[] = $listed;
            }
        }

        $manifest = $valid && is_array($data)
            ? new self(
                $text($data['version'] ?? null) ?? '',
                $text($data['createdAt'] ?? null) ?? '',
                $text($data['installationId'] ?? null) ?? '',
                $text($database['driver'] ?? null) ?? '',
                $text($database['prefix'] ?? null) ?? '',
                $text($database['file'] ?? null) ?? '',
                is_bool($data['media'] ?? null) ? $data['media'] : is_int($contents['media'] ?? null) && $contents['media'] > 0,
                $files,
                [],
                BackupReason::fromArray($data['reason'] ?? null),
                ContentCount::fromArray($data['content'] ?? null),
            )
            : null;

        return $manifest ?? throw new BackupFailed('unreadable', 'The manifest is not one Croon wrote.');
    }

    /**
     * How many files each part holds: `schema`, `project` (the logos and icon under
     * `storage/project/`), `private` (packages' files under
     * `storage/private/`), and `media`.
     *
     * @return array{schema: int, project: int, private: int, media: int}
     */
    public function counts(): array
    {
        $counts = ['schema' => 0, 'project' => 0, 'private' => 0, 'media' => 0];

        foreach ($this->files as $file) {
            match (true) {
                str_starts_with($file->path, 'schema/') => $counts['schema']++,
                str_starts_with($file->path, 'storage/project/') => $counts['project']++,
                str_starts_with($file->path, 'storage/private/') => $counts['private']++,
                str_starts_with($file->path, 'media/') => $counts['media']++,
                default => null,
            };
        }

        return $counts;
    }

    public function toJson(): string
    {
        return json_encode([
            'format' => self::FORMAT,
            'generator' => 'Croon',
            'version' => $this->version,
            'createdAt' => $this->createdAt,
            'installationId' => $this->installationId,
            'database' => ['driver' => $this->driver, 'prefix' => $this->prefix, 'file' => $this->database],
            'reason' => $this->reason?->toArray(),
            'content' => $this->content?->toArray(),
            'media' => $this->media,
            'contents' => $this->counts(),
            'files' => array_map(static fn(ArchivedFile $file): array => $file->toArray(), $this->files),
            'skipped' => $this->skipped,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
}
