<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Backups\BackupFailed;
use Croon\Jobs\Job;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;

/**
 * The `storage/packages/` folder, never served, as `storage/backups/` is:
 * packages exported here and those uploaded to be imported
 * (`package-{date}-{time}-{random}.zip`, each with its summary, `.json`;
 * 128 random bits, so a package left for a moment where a web server
 * could serve it, such as beside the single-file installer, cannot be
 * found by its name; packages named before had 24)
 * and, under `work/`, the files of the jobs that make, inspect, and import
 * them, named after the job. Packages reach people only through the
 * authenticated download.
 */
final readonly class PackageStore
{
    public const string FILE_PATTERN = 'package-[0-9]{8}-[0-9]{6}-(?:[0-9a-f]{32}|[0-9a-f]{6})\.zip';

    /**
     * The largest package anyone uploads, 20 GiB: a bound on the disk an
     * unfinished upload can take, not on what Croon reads.
     */
    public const int MAX_UPLOAD_BYTES = 21_474_836_480;

    public function __construct(private string $directory) {}

    public static function nameFor(DateTimeImmutable $moment): string
    {
        return 'package-' . $moment->setTimezone(new DateTimeZone('UTC'))->format('Ymd-His') . '-' . bin2hex(random_bytes(16)) . '.zip';
    }

    public static function isName(string $file): bool
    {
        return preg_match('/^' . self::FILE_PATTERN . '$/D', $file) === 1;
    }

    /**
     * Packages, the latest added first.
     *
     * @return list<Package>
     */
    public function all(): array
    {
        $packages = [];

        foreach (glob($this->directory . '/package-*.zip') ?: [] as $path) {
            $package = $this->find(basename($path));

            if ($package !== null) {
                $packages[] = $package;
            }
        }

        usort($packages, static fn(Package $a, Package $b): int => [$b->addedAt, $b->file] <=> [$a->addedAt, $a->file]);

        return $packages;
    }

    public function find(string $file): ?Package
    {
        if (! self::isName($file) || ! is_file($this->path($file))) {
            return null;
        }

        try {
            $data = json_decode((string) @file_get_contents($this->path($file) . '.json'), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $package = is_array($data) ? Package::fromArray($data) : null;

        return $package !== null && $package->file === $file ? $package : null;
    }

    public function path(string $file): string
    {
        return $this->directory . '/' . $file;
    }

    /**
     * Moves a finished archive into place with its summary: one this
     * installation made, or an upload.
     *
     * @throws BackupFailed `write_failed`
     */
    public function publish(string $archive, Package $package): void
    {
        $this->ensureDirectory($this->directory);
        $path = $this->path($package->file) . '.json';
        $partial = $path . '.' . bin2hex(random_bytes(4)) . '.part';
        $json = json_encode($package->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (@file_put_contents($partial, $json . "\n") === false || ! @rename($partial, $path)) {
            @unlink($partial);

            throw new BackupFailed('write_failed', 'Could not save the package summary.');
        }

        if (! @rename($archive, $this->path($package->file))) {
            @unlink($path);

            throw new BackupFailed('write_failed', 'Could not move the package into place.');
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
     * The type of the package job `$job` makes or imports; a job that
     * cannot tell reads as complete, the most guarded.
     */
    public function typeOf(Job $job): PackageType
    {
        if ($job->kind === PackageBuilder::KIND) {
            $type = JobData::text($job->input, 'type');
        } else {
            $package = $this->find(JobData::text($job->input, 'file') ?? '');
            $type = $package !== null ? $package->type : JobData::text($job->report, 'package', 'type');
        }

        return PackageType::tryFrom($type ?? '') ?? PackageType::Complete;
    }

    /**
     * Deletes the oldest packages of `$types` exported here beyond the
     * newest `$keep` of those types, but never those in `$protected` (one
     * being inspected or imported), and returns their names. An export
     * prunes only the types its maker handles, so it never deletes, nor
     * names, a package they may not see. Uploaded packages are never
     * deleted this way: one may wait to be inspected, and only someone
     * deletes it by hand.
     *
     * @param  list<string>  $protected
     * @param  list<PackageType>  $types
     * @return list<string>
     */
    public function prune(int $keep, array $protected, array $types): array
    {
        $removed = [];

        $exported = array_values(array_filter(
            $this->all(),
            static fn(Package $package): bool => $package->source === Package::EXPORTED && in_array($package->packageType(), $types, true),
        ));

        foreach (array_slice($exported, max(1, $keep)) as $package) {
            if (! in_array($package->file, $protected, true)) {
                $this->delete($package->file);
                $removed[] = $package->file;
            }
        }

        return $removed;
    }

    /**
     * A work file of job `$jobId`, such as the archive it writes (`zip`).
     *
     * @throws BackupFailed `write_failed`
     */
    public function workPath(string $jobId, string $extension): string
    {
        $this->ensureDirectory($this->directory . '/work');

        return "{$this->directory}/work/{$jobId}.{$extension}";
    }

    /**
     * Removes the work files of job `$jobId`.
     */
    public function removeWork(string $jobId): void
    {
        foreach (glob($this->directory . '/work/' . $jobId . '.*') ?: [] as $path) {
            @unlink($path);
        }
    }

    /**
     * Removes the work files of every job but those in `$activeJobIds`:
     * jobs cancelled, finished, or stopped for good.
     *
     * @param  list<string>  $activeJobIds
     */
    public function removeStaleWork(array $activeJobIds): void
    {
        foreach (glob($this->directory . '/work/*') ?: [] as $path) {
            if (! in_array(explode('.', basename($path))[0], $activeJobIds, true)) {
                @unlink($path);
            }
        }
    }

    /**
     * Free space on the disk that holds the packages, in bytes, or null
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
            throw new BackupFailed('write_failed', 'Could not create the packages folder in storage/.');
        }
    }
}
