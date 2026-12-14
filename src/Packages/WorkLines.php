<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Backups\BackupFailed;
use Croon\Backups\WorkFile;

/**
 * A work file a package job appends lines to across batches (the records
 * of a model, the assets, the files to add), as `ListedFiles` does for a
 * backup: opening it cuts off what a failed batch appended after the last
 * saved one (`$bytes`), so a batch that runs again writes its lines once.
 *
 * Mutable by design: it counts the bytes it appends.
 */
final class WorkLines
{
    /**
     * @throws BackupFailed `write_failed`
     */
    public function __construct(
        public readonly string $path,
        private int $bytes,
    ) {
        fclose(WorkFile::open($path, $bytes));
    }

    /**
     * Appends one JSON line.
     *
     * @param  array<mixed>  $data
     *
     * @throws BackupFailed `write_failed`
     */
    public function json(array $data): void
    {
        $this->append(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /**
     * Appends a pair of paths, URL-encoded so any name fits on one line.
     *
     * @throws BackupFailed `write_failed`
     */
    public function pair(string $first, string $second): void
    {
        $this->append(rawurlencode($first) . ' ' . rawurlencode($second) . "\n");
    }

    /**
     * Reads a line `pair()` wrote.
     *
     * @return array{string, string}
     */
    public static function readPair(string $line): array
    {
        $parts = explode(' ', rtrim($line, "\n"), 2);

        return [rawurldecode($parts[0]), rawurldecode($parts[1] ?? '')];
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * @throws BackupFailed `write_failed`
     */
    private function append(string $line): void
    {
        if (@file_put_contents($this->path, $line, FILE_APPEND) !== strlen($line)) {
            throw new BackupFailed('write_failed', 'Could not write a work file of the package.');
        }

        $this->bytes += strlen($line);
    }
}
