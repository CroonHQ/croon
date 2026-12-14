<?php

declare(strict_types=1);

namespace Croon\Media;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The public `media/` folder. Every file of an asset sits under its
 * revision: the original at `{id}/r{revision}/{file}`, and derived images at
 * `{id}/r{revision}/{variant}/{stem}.{format}`, made on first request; the
 * working copy of an image too large to process, when it has one, at
 * `{id}/r{revision}/copy/{stem}.{extension}`. A new file or focal point is a new revision, so no path ever names other
 * bytes than it did, every file can be cached for good, and an image made
 * from an earlier revision is never served for the current one, even if
 * its making finished after the change. The web server serves these files
 * itself, with the rules of `media/.htaccess` (or the equivalent nginx
 * rules): no scripts run there, no folder is listed, and the browser may
 * not guess another type.
 *
 * A file of no known type (`AssetKind::File`) is stored as `file.bin`,
 * whatever its name: its address names a file that does not exist, so the
 * web server sends it to `index.php`, which serves it as a download. No
 * extension but those of known types is ever in the folder, so a server
 * keeps the site safe whatever its rules for other extensions are.
 *
 * Originals stored before revisions were part of their path sit at
 * `{id}/{file}`; `settle()` moves one into its revision the first time it
 * is needed (a request for its address, a derived image, a change), so no
 * migration has to move every file at once.
 */
final readonly class MediaFiles
{
    /** The name every file of no known type is stored with. */
    private const string ANY_FILE = 'file.bin';

    public function __construct(private string $directory) {}

    public function originalPath(Asset $asset): string
    {
        $file = $asset->kind === AssetKind::File ? self::ANY_FILE : $asset->file;

        return "{$this->directory}/{$asset->id}/r{$asset->revision}/{$file}";
    }

    public function variantPath(Asset $asset, Variant $variant, string $format): string
    {
        return "{$this->directory}/{$asset->id}/r{$asset->revision}/{$variant->segment()}/{$asset->stem()}.{$format}";
    }

    public function copyPath(Asset $asset, WorkingCopy $copy): string
    {
        return "{$this->directory}/{$asset->id}/r{$asset->revision}/copy/{$asset->stem()}.{$copy->extension()}";
    }

    /**
     * Moves an original stored before revisions were part of the path to
     * where the asset's revision puts it; does nothing when it is there.
     */
    public function settle(Asset $asset): void
    {
        $legacy = "{$this->directory}/{$asset->id}/{$asset->file}";
        $path = $this->originalPath($asset);

        if (! is_file($path) && is_file($legacy)) {
            self::ensureDirectory(dirname($path));
            rename($legacy, $path);
        }
    }

    /**
     * Copies the original of `$from`, and its working copy if it has one,
     * to where `$to`, a later revision of the same file (its focal point
     * moved), keeps them. The files of `$from` stay until the change is
     * saved, so a change that is undone still finds them.
     */
    public function copyOriginal(Asset $from, Asset $to): void
    {
        $this->settle($from);
        self::copy($this->originalPath($from), $this->originalPath($to));

        if ($from->copy !== null) {
            self::copy($this->copyPath($from, $from->copy), $this->copyPath($to, $from->copy));
        }
    }

    /**
     * Writes an asset's original from `$write`, which receives the path to
     * write to; the file appears complete or not at all, and replaces one
     * with the same name.
     *
     * @param  callable(string): void  $write
     */
    public function storeOriginal(Asset $asset, callable $write): void
    {
        self::store($this->originalPath($asset), $write);
    }

    /**
     * Writes an asset's working copy from `$write`, as `storeOriginal()`
     * writes its original.
     *
     * @param  callable(string): void  $write
     */
    public function storeCopy(Asset $asset, WorkingCopy $copy, callable $write): void
    {
        self::store($this->copyPath($asset, $copy), $write);
    }

    /**
     * @param  callable(string): void  $write
     */
    private static function store(string $path, callable $write): void
    {
        self::ensureDirectory(dirname($path));
        $partial = $path . '.' . bin2hex(random_bytes(4)) . '.part';

        try {
            $write($partial);

            if (! rename($partial, $path)) {
                throw new RuntimeException('Could not store the file.');
            }
        } finally {
            if (is_file($partial)) {
                unlink($partial);
                // Folders made for a file that never came, if nothing else is in them.
                self::removeIfEmpty(dirname($path));
                self::removeIfEmpty(dirname($path, 2));
            }
        }
    }

    private static function removeIfEmpty(string $directory): void
    {
        if (is_dir($directory) && count(scandir($directory) ?: ['.', '..', 'unknown']) === 2) {
            rmdir($directory);
        }
    }

    /**
     * Removes what an asset has from before its revision: earlier originals
     * and their derived images, made again on request under the current
     * one. Called once the change to that revision is saved; a later
     * revision, which a change saved since may have written, stays. Files
     * are removed one by one; one that a request is still writing (or its
     * lock) stays, harmlessly, under a revision no address names, and goes
     * with the next removal.
     */
    public function removeEarlierRevisions(Asset $asset): void
    {
        foreach (glob("{$this->directory}/{$asset->id}/*") ?: [] as $entry) {
            if (preg_match('/^r(\d+)$/D', basename($entry), $match) === 1 && (int) $match[1] >= $asset->revision) {
                continue;
            }

            is_dir($entry) ? self::removeTree($entry) : @unlink($entry);
        }
    }

    /**
     * Removes one revision of an asset whose files could not all be stored,
     * or that a change undone before it was saved left behind, and the
     * asset's folder when that leaves it empty.
     */
    public function removeRevision(Asset $asset): void
    {
        self::removeTree("{$this->directory}/{$asset->id}/r{$asset->revision}");
        self::removeIfEmpty("{$this->directory}/{$asset->id}");
    }

    /**
     * Removes everything an asset has in the folder.
     */
    public function remove(string $assetId): void
    {
        self::removeTree("{$this->directory}/{$assetId}");
    }

    public static function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! mkdir($directory, 0o775, true) && ! is_dir($directory)) {
            throw new RuntimeException(sprintf('Could not create "%s".', $directory));
        }
    }

    /**
     * Copies a file as `store()` writes one: complete or not at all.
     */
    private static function copy(string $from, string $to): void
    {
        self::store($to, static function (string $partial) use ($from): void {
            if (! copy($from, $partial)) {
                throw new RuntimeException('Could not copy the file.');
            }
        });
    }

    /**
     * Removes a folder and what it holds, leaving what cannot be removed,
     * such as a file another request is writing.
     */
    private static function removeTree(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                // Another request may have removed it, or still be writing in it.
                $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
