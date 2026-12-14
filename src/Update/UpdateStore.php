<?php

declare(strict_types=1);

namespace Croon\Update;

use FilesystemIterator;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The `storage/update/` folder, never served:
 *
 * - `check.json`: the last check for updates, with the signed manifest of
 *   the release it found, shown again without asking the feed;
 * - `work/`: the update being prepared, its manifest (`manifest.json`)
 *   and archive (`release.zip`);
 * - `staging/`: the release's files, extracted and checked, waiting to
 *   replace the installation's;
 * - `rollback/`: the files the last update replaced or removed, and
 *   `rollback.json`, what it added, so a failed update is undone and a
 *   finished one can be undone by hand.
 *
 * `storage/pro-update/` is one too, for installing Croon Pro: its
 * `check.json`, `work/`, `staging/`, and `previous/`, the Pro the last
 * install replaced.
 */
final readonly class UpdateStore
{
    public function __construct(public string $directory) {}

    public function path(string $file): string
    {
        return $this->directory . '/' . $file;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readJson(string $file): ?array
    {
        if (! is_file($this->path($file))) {
            return null;
        }

        try {
            $data = json_decode((string) @file_get_contents($this->path($file)), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY) : null;
    }

    /**
     * Writes a file atomically, through a temporary file beside it.
     *
     * @throws UpdateFailed `write_failed`
     */
    public function write(string $file, string $contents): void
    {
        $path = $this->path($file);
        self::ensureDirectory(dirname($path));
        $partial = $path . '.' . bin2hex(random_bytes(4)) . '.part';

        if (@file_put_contents($partial, $contents) === false || ! @rename($partial, $path)) {
            if (is_file($partial)) {
                unlink($partial);
            }

            throw new UpdateFailed('write_failed', sprintf('Could not write %s.', $file));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws UpdateFailed `write_failed`
     */
    public function writeJson(string $file, array $data): void
    {
        $this->write($file, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    }

    public function delete(string $file): void
    {
        $path = $this->path($file);

        if (is_dir($path) && ! is_link($path)) {
            self::removeTree($path);
        } elseif (is_file($path) || is_link($path)) {
            unlink($path);
        }
    }

    /**
     * Removes what an update in preparation left: its work files and
     * staged release.
     */
    public function clearWork(): void
    {
        $this->delete('work');
        $this->delete('staging');
    }

    /**
     * Free bytes on the disk that holds the installation, or null where the
     * host does not tell.
     */
    public function freeBytes(): ?int
    {
        $free = function_exists('disk_free_space') ? @disk_free_space(dirname($this->directory)) : false;

        return is_float($free) ? (int) $free : null;
    }

    /**
     * @throws UpdateFailed `write_failed`
     */
    public static function ensureDirectory(string $directory): void
    {
        $existing = $directory;

        while (! file_exists($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }

        // A file where a folder belongs, or a folder that cannot be written.
        if (! is_dir($existing) || (! is_dir($directory) && ! is_writable($existing))) {
            throw new UpdateFailed('write_failed', sprintf('Could not create %s.', basename($directory)));
        }

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new UpdateFailed('write_failed', sprintf('Could not create %s.', basename($directory)));
        }
    }

    /**
     * Deletes a folder and everything in it, without following links.
     */
    public static function removeTree(string $directory): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() && ! $entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
