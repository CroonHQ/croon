<?php

declare(strict_types=1);

namespace Croon\Schema\Seeders;

use Croon\Schema\CanonicalJson;
use Croon\Validation\ValidationFailed;
use FilesystemIterator;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Reads and writes `schema/seeders/`: one canonical JSON file per record
 * marked as initial data, in a folder named after its model's API name
 * (`seeders/{apiKey}/{record id}.json`), and the originals of the assets
 * they use (`seeders/assets/{asset id}/{file}`), each kept while a seeder
 * uses it. They travel with the schema files (a pull, an upload, a backup),
 * and the schema folder's `.htaccess` keeps them from being served. A
 * record is marked exactly when its file is here, so the files are the one
 * place that says so, for every installation that shares them.
 */
final readonly class SeederFiles
{
    public const string FOLDER = 'seeders';

    public const string ASSETS = 'assets';

    /**
     * @param  string  $folder  the schema folder
     */
    public function __construct(private string $folder) {}

    /**
     * Every seeder in file order, and the errors of the files that do not
     * read, by `seeders/{apiKey}/{file}: {path}`.
     *
     * @return array{seeders: list<Seeder>, errors: array<string, string>}
     */
    public function read(): array
    {
        $paths = glob($this->folder . '/' . self::FOLDER . '/*/*.json') ?: [];
        sort($paths, SORT_STRING);
        $seeders = [];
        $errors = [];
        $ids = [];

        foreach ($paths as $path) {
            $file = $this->relative($path);

            try {
                $seeder = Seeder::read(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR), $file);
            } catch (JsonException) {
                $errors[$file] = 'invalid_json';

                continue;
            } catch (ValidationFailed $exception) {
                foreach ($exception->errors as $key => $code) {
                    $errors["{$file}: {$key}"] = $code;
                }

                continue;
            }

            if (isset($ids[$seeder->id])) {
                $errors["{$file}: id"] = 'taken';

                continue;
            }

            $ids[$seeder->id] = true;
            $seeders[] = $seeder;
        }

        return ['seeders' => $seeders, 'errors' => $errors];
    }

    /**
     * The seeder in `$file` (a path under the schema folder), or null when
     * it is gone or does not read.
     */
    public function readOne(string $file): ?Seeder
    {
        $path = $this->path($file);

        if (! str_starts_with($file, self::FOLDER . '/') || str_contains($file, '..') || ! is_file($path)) {
            return null;
        }

        try {
            return Seeder::read(json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR), $file);
        } catch (JsonException|ValidationFailed) {
            return null;
        }
    }

    /**
     * The path under the schema folder of the seeder of record `$id`, or
     * null when the record is not marked as initial data.
     */
    public function fileOf(string $id): ?string
    {
        if (preg_match(Seeder::UUID_PATTERN, $id) !== 1) {
            return null;
        }

        $paths = array_values(array_filter(glob($this->folder . '/' . self::FOLDER . "/*/{$id}.json") ?: [], is_file(...)));
        sort($paths, SORT_STRING);

        return $paths === [] ? null : $this->relative($paths[0]);
    }

    /**
     * Those of the records `$ids` that are marked as initial data, read
     * from the folder once, for a list of records.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function markedAmong(array $ids): array
    {
        $marked = array_map(
            static fn(string $path): string => basename($path, '.json'),
            glob($this->folder . '/' . self::FOLDER . '/*/*.json') ?: [],
        );

        return array_values(array_intersect($ids, $marked));
    }

    public function has(string $id): bool
    {
        return $this->fileOf($id) !== null;
    }

    /**
     * The file's path on disk, from its path under the schema folder.
     */
    public function path(string $file): string
    {
        return $this->folder . '/' . $file;
    }

    /**
     * A digest of a seeder file's contents, so a check can tell whether it
     * changed since; empty when it is gone.
     */
    public function digest(string $file): string
    {
        $hash = is_file($this->path($file)) ? hash_file('sha256', $this->path($file)) : false;

        return is_string($hash) ? $hash : '';
    }

    /**
     * Writes a seeder, when it differs from what its file holds, copies the
     * originals of its assets that are not there yet or changed (from
     * `$originals`, paths on disk by asset ID), and removes what no seeder
     * uses any more: the file of the same record in another model's folder
     * (its model was renamed) and asset files.
     *
     * @param  array<string, string>  $originals
     */
    public function write(Seeder $seeder, array $originals): void
    {
        foreach ($seeder->assets as $asset) {
            $source = $originals[$asset->id] ?? null;

            if ($source !== null && is_file($source)) {
                $this->copy($source, $this->path(self::FOLDER . '/' . $asset->file));
            }
        }

        $contents = CanonicalJson::encode($seeder, pretty: true) . "\n";
        $path = $this->path($seeder->file);

        if (! is_file($path) || file_get_contents($path) !== $contents) {
            self::ensureDirectory(dirname($path));
            self::put($path, $contents);
        }

        foreach (glob($this->folder . '/' . self::FOLDER . "/*/{$seeder->id}.json") ?: [] as $other) {
            if ($this->relative($other) !== $seeder->file) {
                self::unlink($other);
            }
        }

        $this->removeUnused();
    }

    /**
     * Removes the seeder of record `$id`, if any, and the asset files no
     * other seeder uses.
     */
    public function remove(string $id): void
    {
        $file = $this->fileOf($id);

        while ($file !== null) {
            self::unlink($this->path($file));
            $folder = dirname($this->path($file));

            if ((glob($folder . '/*') ?: []) === []) {
                rmdir($folder);
            }

            $file = $this->fileOf($id);
        }

        $this->removeUnused();
    }

    /**
     * Removes the asset originals no readable seeder lists: the folders of
     * assets none uses, and in the others, files other than the one listed
     * (the asset's file was replaced). Nothing is removed while a seeder
     * file does not read: it may use them.
     */
    private function removeUnused(): void
    {
        $read = $this->read();
        $used = [];

        if ($read['errors'] !== []) {
            return;
        }

        foreach ($read['seeders'] as $seeder) {
            foreach ($seeder->assets as $asset) {
                $used[$asset->id][basename($asset->file)] = true;
            }
        }

        foreach (glob($this->folder . '/' . self::FOLDER . '/' . self::ASSETS . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $id = basename($folder);

            if (! isset($used[$id])) {
                self::removeTree($folder);

                continue;
            }

            foreach (glob($folder . '/*') ?: [] as $path) {
                if (! isset($used[$id][basename($path)])) {
                    is_dir($path) ? self::removeTree($path) : self::unlink($path);
                }
            }
        }
    }

    /**
     * Copies a file unless the target already holds the same bytes.
     */
    private function copy(string $source, string $target): void
    {
        if (is_file($target) && filesize($target) === filesize($source) && hash_file('sha256', $target) === hash_file('sha256', $source)) {
            return;
        }

        self::ensureDirectory(dirname($target));
        $temporary = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (! copy($source, $temporary) || ! rename($temporary, $target)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException(sprintf('Could not copy %s.', $target));
        }
    }

    private function relative(string $path): string
    {
        return substr($path, strlen($this->folder) + 1);
    }

    private static function put(string $path, string $contents): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (file_put_contents($temporary, $contents, LOCK_EX) === false || ! rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException(sprintf('Could not write %s.', $path));
        }
    }

    private static function unlink(string $path): void
    {
        if (is_file($path) && ! unlink($path)) {
            throw new RuntimeException(sprintf('Could not delete %s.', $path));
        }
    }

    private static function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! mkdir($directory, 0o775, true) && ! is_dir($directory)) {
            throw new RuntimeException(sprintf('Cannot create %s.', $directory));
        }
    }

    private static function removeTree(string $directory): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }

        rmdir($directory);
    }
}
