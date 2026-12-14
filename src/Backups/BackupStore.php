<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Packages\PackageStore;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;

/**
 * The `storage/backups/` folder: finished backups
 * (`backup-{date}-{time}-{random}.zip`, each with its summary, `.json`)
 * and, under `work/`, the files of the backup being made, named after its
 * job. `storage/` is never served, so backups reach people only through
 * the authenticated download.
 */
final readonly class BackupStore
{
    public const string FILE_PATTERN = 'backup-[0-9]{8}-[0-9]{6}-[0-9a-f]{6}\.zip';

    /** The largest backup people may upload. */
    public const int MAX_UPLOAD_BYTES = PackageStore::MAX_UPLOAD_BYTES;

    public function __construct(private string $directory) {}

    public static function nameFor(DateTimeImmutable $moment): string
    {
        return 'backup-' . $moment->setTimezone(new DateTimeZone('UTC'))->format('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.zip';
    }

    public static function isName(string $file): bool
    {
        return preg_match('/^' . self::FILE_PATTERN . '$/D', $file) === 1;
    }

    /**
     * Finished backups, newest first (by the job that made them, whose
     * IDs follow time, as file names cannot within one second).
     *
     * @return list<Backup>
     */
    public function all(): array
    {
        $backups = [];

        foreach (glob($this->directory . '/backup-*.zip') ?: [] as $path) {
            $backup = self::isName(basename($path)) ? $this->find(basename($path)) : null;

            if ($backup !== null) {
                $backups[] = $backup;
            }
        }

        usort($backups, static fn(Backup $a, Backup $b): int => [$b->createdAt, $b->job] <=> [$a->createdAt, $a->job]);

        return $backups;
    }

    public function find(string $file): ?Backup
    {
        if (! self::isName($file) || ! is_file($this->path($file))) {
            return null;
        }

        try {
            $data = json_decode((string) @file_get_contents($this->path($file) . '.json'), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $backup = is_array($data) ? Backup::fromArray($data) : null;

        return $backup !== null && $backup->file === $file ? $backup : null;
    }

    public function path(string $file): string
    {
        return $this->directory . '/' . $file;
    }

    /**
     * Moves a finished archive from the work folder into place, with its summary.
     *
     * @throws BackupFailed
     */
    public function publish(string $archive, Backup $backup): void
    {
        $this->save($backup);

        if (! @rename($archive, $this->path($backup->file))) {
            @unlink($this->path($backup->file) . '.json');

            throw new BackupFailed('write_failed', 'Could not move the backup into place.');
        }
    }

    /**
     * Writes a backup's summary, replacing the one it had.
     *
     * @throws BackupFailed
     */
    public function save(Backup $backup): void
    {
        $this->ensureDirectory($this->directory);
        $path = $this->path($backup->file) . '.json';
        $partial = $path . '.' . bin2hex(random_bytes(4)) . '.part';
        $json = json_encode($backup->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($partial, $json . "\n") === false || ! @rename($partial, $path)) {
            @unlink($partial);

            throw new BackupFailed('write_failed', 'Could not save the backup summary.');
        }
    }

    public function delete(string $file): void
    {
        if (self::isName($file)) {
            @unlink($this->path($file));
            @unlink($this->path($file) . '.json');
        }
    }

    /**
     * Deletes the oldest backups here beyond the newest `$keep`, never
     * `$protect`, and returns their names.
     *
     * @return list<string>
     */
    public function prune(int $keep, ?string $protect = null): array
    {
        $backups = $this->all();
        usort($backups, static fn(Backup $a, Backup $b): int => [$b->keptSince(), $b->job] <=> [$a->keptSince(), $a->job]);
        $removed = array_values(array_filter(
            array_map(static fn(Backup $backup): string => $backup->file, array_slice($backups, max(1, $keep))),
            static fn(string $file): bool => $file !== $protect,
        ));

        foreach ($removed as $file) {
            $this->delete($file);
        }

        return $removed;
    }

    /**
     * A file of the backup that job `$jobId` makes, such as its archive (`zip`).
     *
     * @throws BackupFailed
     */
    public function workPath(string $jobId, string $extension): string
    {
        $this->ensureDirectory($this->directory . '/work');

        return "{$this->directory}/work/{$jobId}.{$extension}";
    }

    /**
     * Removes the work files of every job but `$keepJobId`: those of a
     * cancelled or finished job, or of one whose run stopped for good.
     */
    public function removeWork(?string $keepJobId = null): void
    {
        foreach (glob($this->directory . '/work/*') ?: [] as $path) {
            if ($keepJobId === null || ! str_starts_with(basename($path), $keepJobId . '.')) {
                @unlink($path);
            }
        }
    }

    /**
     * Free space on the disk that holds the backups, in bytes, or null
     * where the host does not tell.
     */
    public function freeBytes(): ?int
    {
        if (! function_exists('disk_free_space')) {
            return null;
        }

        $free = @disk_free_space(is_dir($this->directory) ? $this->directory : dirname($this->directory));

        return $free === false ? null : (int) $free;
    }

    /**
     * @throws BackupFailed
     */
    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0o775, true) && ! is_dir($directory)) {
            throw new BackupFailed('write_failed', 'Could not create the backups folder in storage/.');
        }
    }
}
