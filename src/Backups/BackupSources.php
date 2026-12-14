<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Paths;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The files of an installation a backup holds besides its database, by
 * their path from the installation root, which is also their path in the
 * archive: `schema/`, the project's logos and icon in `storage/project/`,
 * packages' private files in `storage/private/<package>/` (not their
 * `work/` folders), and, when chosen, the media library's originals and
 * working copies in `media/`. Derived image sizes are left out (they are
 * made again on request), and so are files being written (`.part`), locks,
 * hidden files, links, and files a server could run, which Croon never
 * keeps. Nothing else in `storage/` is read: not the database file itself,
 * sessions, unfinished uploads, or other backups, and `config.php`, which
 * holds the installation's secret, never is.
 */
final readonly class BackupSources
{
    /**
     * An original in `media/`: `{asset ID}/r{revision}/{file}`, or
     * `{asset ID}/{file}` when stored before revisions were in the path; or
     * a working copy, `{asset ID}/r{revision}/copy/{file}`.
     */
    private const string MEDIA_ORIGINAL = '#^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/(?:r[1-9][0-9]*/(?:copy/)?)?[^/]+$#';

    /** A package's private file, outside its folder of work files: `{package}/{file}`. */
    private const string PRIVATE_FILE = '#^[^/]+/(?!work/).#';

    /** Files a server could run. */
    private const string EXECUTABLE = '/\.(?:php[0-9]*|phps|phtml|pht|phar|shtml?|cgi|fcgi|pl|py|sh|aspx?|jspx?)$/iD';

    public function __construct(private Paths $paths) {}

    /**
     * Sorted paths, so a list written once is read the same in every batch.
     *
     * @return list<string>
     */
    public function list(bool $media): array
    {
        $files = [
            ...$this->under('schema'),
            ...$this->under('storage/project'),
            ...$this->under('storage/private'),
            ...($media ? $this->under('media') : []),
        ];
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Whether `$path`, from the installation root, is one a backup may
     * hold: in one of its folders, not one a server could run, and with no
     * hidden or relative name on the way. An uploaded archive may name any.
     */
    public static function holds(string $path): bool
    {
        if (preg_match('#(?:^|/)(?:\.|/|$)|[\\\\\x00]#', $path) === 1 || preg_match(self::EXECUTABLE, $path) === 1) {
            return false;
        }

        return match (true) {
            str_starts_with($path, 'schema/'), str_starts_with($path, 'storage/project/') => true,
            str_starts_with($path, 'storage/private/') => preg_match(self::PRIVATE_FILE, substr($path, strlen('storage/private/'))) === 1,
            str_starts_with($path, 'media/') => preg_match(self::MEDIA_ORIGINAL, substr($path, strlen('media/'))) === 1,
            default => false,
        };
    }

    /**
     * The files of `schema/` alone, sorted, as a project package carries them.
     *
     * @return list<string>
     */
    public function schema(): array
    {
        $files = $this->under('schema');
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Files someone put among those a restore replaces, which no backup
     * would hold: links, files a server could run, and names that are not
     * UTF-8, which the archive leaves out. Restoring would lose them.
     *
     * @return list<string>
     */
    public function unheld(bool $media): array
    {
        $files = [];

        foreach (['schema', 'storage/project', 'storage/private', ...($media ? ['media'] : [])] as $folder) {
            foreach ($this->entries($folder) as $relative => $entry) {
                $replaced = match ($folder) {
                    'storage/private' => preg_match(self::PRIVATE_FILE, $relative) === 1,
                    // What else its folders hold are sizes made from the originals.
                    'media' => preg_match(self::MEDIA_ORIGINAL, $relative) === 1,
                    default => true,
                };

                if ($replaced && ($entry->isLink() || ! self::holds($folder . '/' . $relative) || ! mb_check_encoding($relative, 'UTF-8'))) {
                    $files[] = $folder . '/' . $relative;
                }
            }
        }

        return $files;
    }

    /**
     * The files under `$folder` (from the root) a backup holds.
     *
     * @return list<string>
     */
    private function under(string $folder): array
    {
        $files = [];

        foreach ($this->entries($folder) as $relative => $entry) {
            if ($entry->isFile() && ! $entry->isLink() && self::holds($folder . '/' . $relative)) {
                $files[] = $folder . '/' . $relative;
            }
        }

        return $files;
    }

    /**
     * The files and links under `$folder`, by their path from it, but the
     * hidden ones, those being written, and locks.
     *
     * @return iterable<string, SplFileInfo>
     */
    private function entries(string $folder): iterable
    {
        $root = $this->paths->root . '/' . $folder;

        if (! is_dir($root)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($entries as $entry) {
            if (! $entry instanceof SplFileInfo) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));

            if (preg_match('#(?:^|/)\.|\.(?:part|lock)$#D', $relative) !== 1) {
                yield $relative => $entry;
            }
        }
    }
}
