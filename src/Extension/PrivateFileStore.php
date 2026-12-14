<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Database\Connection;
use Croon\Support\Uuid;
use DateTimeImmutable;
use JsonException;
use RuntimeException;

/**
 * A package's private files under `storage/private/<package>/`: each one
 * by its UUID, beside a JSON file with the name, type, and size it was
 * kept with. The folder is never served: the web server sends every
 * request outside `assets/` and `media/` to Croon, and an `.htaccess`
 * refuses it even without the rewrite. A deletion waits for the current
 * transaction to commit, so a change that rolls back keeps its files.
 * Work files (`workPath()`) live in its `work/` folder until their
 * writer removes them, or `removeStaleWork()` does a day later.
 */
final readonly class PrivateFileStore implements PrivateFiles
{
    private const string ID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';

    /** The folder of work files, inside the package's. */
    private const string WORK = 'work';

    /**
     * @param  string  $folder  `storage/private/<package>`
     */
    public function __construct(
        private string $folder,
        private Connection $connection,
    ) {}

    public function store(string $tmpPath, string $name, string $type): string
    {
        $this->prepareFolder();
        $id = Uuid::v7();
        $size = filesize($tmpPath);

        if ($size === false || ! copy($tmpPath, $this->folder . '/' . $id)) {
            throw new RuntimeException(sprintf('Cannot keep the file "%s".', $tmpPath));
        }

        $meta = json_encode(['name' => $name, 'type' => $type, 'size' => $size], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (file_put_contents($this->folder . '/' . $id . '.json', $meta) === false) {
            unlink($this->folder . '/' . $id);

            throw new RuntimeException(sprintf('Cannot keep the file "%s".', $tmpPath));
        }

        return $id;
    }

    public function open(string $id): ?PrivateFile
    {
        if (preg_match(self::ID, $id) !== 1 || ! is_file($this->folder . '/' . $id) || ! is_file($this->folder . '/' . $id . '.json')) {
            return null;
        }

        try {
            $meta = json_decode((string) file_get_contents($this->folder . '/' . $id . '.json'), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($meta) || ! is_string($meta['name'] ?? null) || ! is_string($meta['type'] ?? null) || ! is_int($meta['size'] ?? null)) {
            return null;
        }

        return new PrivateFile($id, $meta['name'], $meta['type'], $meta['size'], $this->folder . '/' . $id);
    }

    public function delete(string $id): void
    {
        if (preg_match(self::ID, $id) !== 1) {
            return;
        }

        $this->connection->afterCommit(function () use ($id): void {
            foreach ([$this->folder . '/' . $id, $this->folder . '/' . $id . '.json'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        });
    }

    public function workPath(): string
    {
        $this->prepareFolder();
        $folder = $this->folder . '/' . self::WORK;

        if (! is_dir($folder) && ! mkdir($folder, 0o775, true) && ! is_dir($folder)) {
            throw new RuntimeException(sprintf('Cannot create %s.', $folder));
        }

        return $folder . '/' . Uuid::v7();
    }

    /**
     * Removes the work files of every package under `$privateFolder`
     * (`storage/private/`) last changed before `$before`, which their
     * writers left, such as when a request ran out of time.
     */
    public static function removeStaleWork(string $privateFolder, DateTimeImmutable $before): void
    {
        foreach (glob($privateFolder . '/*/' . self::WORK . '/*') ?: [] as $file) {
            $changed = filemtime($file);

            if (is_file($file) && $changed !== false && $changed < $before->getTimestamp()) {
                unlink($file);
            }
        }
    }

    private function prepareFolder(): void
    {
        if (! is_dir($this->folder) && ! mkdir($this->folder, 0o775, true) && ! is_dir($this->folder)) {
            throw new RuntimeException(sprintf('Cannot create %s.', $this->folder));
        }

        $guard = dirname($this->folder) . '/.htaccess';

        if (! is_file($guard)) {
            file_put_contents($guard, "# Private files are never served, even without mod_rewrite.\nRequire all denied\n");
        }
    }
}
