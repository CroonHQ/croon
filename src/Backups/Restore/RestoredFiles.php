<?php

declare(strict_types=1);

namespace Croon\Backups\Restore;

use Croon\Backups\ArchivedFile;
use Croon\Backups\BackupFailed;
use Croon\Backups\BackupSources;
use Croon\Backups\ZipEntry;
use Croon\Backups\ZipReader;
use Croon\Update\UpdateFailed;
use Croon\Update\UpdateStore;

/**
 * The files of a backup being restored, in `storage/restore/`: extracted
 * to `files/`, checked against the manifest, then exchanged with the
 * installation's, which wait in `previous/` until the restore ends. What
 * is exchanged is each entry of `schema/` and `storage/project/`, each
 * package's folder in `storage/private/`, and, when the backup holds the
 * media library, each asset's in `media/`, by renaming it, so a large
 * library takes no longer than a small one. Anything else in those folders
 * stays: the `.htaccess` rules, and what someone put in `media/` by FTP.
 *
 * Both `exchange()` and `undo()` can run again after stopping halfway:
 * where each entry is tells what was done with it. A request that began
 * before the exchange may make a folder again that has just left, such as
 * for the size of an image: it goes to `displaced/`, so it never keeps the
 * entry of either side from its place.
 */
final readonly class RestoredFiles
{
    private const array FOLDERS = ['schema', 'storage/project', 'storage/private'];

    private const string ASSET_FOLDER = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';

    public function __construct(
        private string $root,
        private UpdateStore $store,
    ) {}

    /**
     * Where an extracted file waits.
     */
    public function path(string $file): string
    {
        return $this->store->path('files/' . $file);
    }

    /**
     * Whether a backup may hold `$path`: the database, or a file
     * `BackupSources` lists.
     */
    public static function accepts(string $path, string $database): bool
    {
        return $path === $database || BackupSources::holds($path);
    }

    /**
     * Writes an entry of the archive to its place, and returns what is
     * wrong with it (`size`, `checksum`, or `unreadable`), or null.
     *
     * @throws BackupFailed `write_failed`
     */
    public function extract(ZipReader $reader, ZipEntry $entry, ArchivedFile $expected): ?string
    {
        if ($entry->size !== $expected->size || $entry->compressedSize !== $expected->size) {
            return 'size';
        }

        $path = $this->path($expected->path);

        try {
            UpdateStore::ensureDirectory(dirname($path));
        } catch (UpdateFailed $exception) {
            throw new BackupFailed('write_failed', $exception->getMessage(), $exception);
        }

        $file = @fopen($path, 'wb');

        if ($file === false) {
            throw new BackupFailed('write_failed', sprintf('Could not write "%s".', $expected->path));
        }

        $hash = hash_init('sha256');

        try {
            $reader->read($entry, static function (string $chunk) use ($file, $hash): void {
                if (@fwrite($file, $chunk) !== strlen($chunk)) {
                    throw new BackupFailed('write_failed', 'Could not extract the backup; the disk may be full.');
                }

                hash_update($hash, $chunk);
            });
        } catch (BackupFailed $exception) {
            if ($exception->reason === 'unreadable') {
                return 'unreadable';
            }

            throw $exception;
        } finally {
            fclose($file);
        }

        return hash_equals($expected->sha256, hash_final($hash)) ? null : 'checksum';
    }

    /**
     * What to exchange: the entries that leave (`out`) and those that
     * arrive (`in`), by path from the installation root.
     *
     * @return array{out: list<string>, in: list<string>}
     */
    public function plan(bool $media): array
    {
        $plan = ['out' => [], 'in' => []];

        foreach ([...self::FOLDERS, ...($media ? ['media'] : [])] as $folder) {
            $plan['out'] = [...$plan['out'], ...self::entries($this->root, $folder)];
            $plan['in'] = [...$plan['in'], ...self::entries($this->store->path('files'), $folder)];
        }

        return $plan;
    }

    /**
     * Takes away what an earlier restore left in `previous/` and could not
     * remove, before a journal tells what is there: an undo would take it
     * for the installation's.
     *
     * @throws BackupFailed `write_failed`
     */
    public function emptyPrevious(): void
    {
        if (is_dir($this->store->path('previous'))) {
            self::move($this->store->path('previous'), $this->store->path('displaced/' . bin2hex(random_bytes(6)) . '/previous'));
        }
    }

    /**
     * @param  list<string>  $out
     * @param  list<string>  $in
     *
     * @throws BackupFailed `write_failed`
     */
    public function exchange(array $out, array $in): void
    {
        foreach ($out as $path) {
            self::move($this->root . '/' . $path, $this->store->path('previous/' . $path));
        }

        $left = array_flip($out);

        foreach ($in as $path) {
            if (isset($left[$path])) {
                $this->displace($path);
            }

            self::move($this->path($path), $this->root . '/' . $path);
        }
    }

    /**
     * @param  list<string>  $out
     * @param  list<string>  $in
     *
     * @throws BackupFailed `write_failed`
     */
    public function undo(array $out, array $in): void
    {
        foreach ($in as $path) {
            // One still waiting never arrived: what has its name is the installation's.
            if (! file_exists($this->path($path)) && file_exists($this->root . '/' . $path)) {
                self::move($this->root . '/' . $path, $this->path($path));
            }
        }

        foreach ($out as $path) {
            if (file_exists($this->store->path('previous/' . $path))) {
                $this->displace($path);
                self::move($this->store->path('previous/' . $path), $this->root . '/' . $path);
            }
        }
    }

    /**
     * Makes room where an entry that left was.
     *
     * @throws BackupFailed `write_failed`
     */
    private function displace(string $path): void
    {
        if (file_exists($this->root . '/' . $path)) {
            self::move($this->root . '/' . $path, $this->store->path('displaced/' . bin2hex(random_bytes(6)) . '/' . basename($path)));
        }
    }

    /**
     * The entries of `$folder` a restore exchanges.
     *
     * @return list<string>
     */
    private static function entries(string $root, string $folder): array
    {
        $path = $root . '/' . $folder;
        $names = is_dir($path) ? scandir($path) : [];

        return array_values(array_map(
            static fn(string $name): string => $folder . '/' . $name,
            array_filter($names === false ? [] : $names, static fn(string $name): bool => ! str_starts_with($name, '.') && match ($folder) {
                'storage/private' => is_dir($path . '/' . $name),
                'media' => is_dir($path . '/' . $name) && preg_match(self::ASSET_FOLDER, $name) === 1,
                default => true,
            }),
        ));
    }

    /**
     * @throws BackupFailed `write_failed`
     */
    private static function move(string $from, string $to): void
    {
        try {
            UpdateStore::ensureDirectory(dirname($to));
        } catch (UpdateFailed $exception) {
            throw new BackupFailed('write_failed', $exception->getMessage(), $exception);
        }

        // Renaming would replace a file that has the place, such as one put there since.
        if (file_exists($to) || ! is_writable(dirname($from)) || ! is_writable(dirname($to)) || ! @rename($from, $to)) {
            throw new BackupFailed('write_failed', sprintf('Could not move "%s" into place.', basename($from)));
        }
    }
}
