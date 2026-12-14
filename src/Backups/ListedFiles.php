<?php

declare(strict_types=1);

namespace Croon\Backups;

use JsonException;

/**
 * What a backup in progress has written, kept one JSON line each in a
 * work file until its manifest lists it all: each entry added, and each
 * file left out with why (`missing`: deleted after it was listed;
 * `name_encoding`: a name that is not UTF-8, which ZIP readers would
 * garble, listed URL-encoded). Opening it cuts off what a failed batch
 * added after the last saved one (`$bytes`).
 *
 * Mutable by design: it counts the bytes it appends.
 */
final class ListedFiles
{
    /**
     * @throws BackupFailed
     */
    public function __construct(
        private readonly string $path,
        private int $bytes,
    ) {
        fclose(WorkFile::open($path, $bytes));
    }

    /**
     * @throws BackupFailed
     */
    public function add(ArchivedFile $file): void
    {
        $this->append($file->toArray());
    }

    /**
     * @throws BackupFailed
     */
    public function skip(string $path, string $reason): void
    {
        $this->append(['path' => mb_check_encoding($path, 'UTF-8') ? $path : implode('/', array_map(rawurlencode(...), explode('/', $path))), 'skipped' => $reason]);
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * The entries added, and the files left out with why.
     *
     * @return array{list<ArchivedFile>, list<array{path: string, reason: string}>}
     *
     * @throws BackupFailed
     */
    public function all(): array
    {
        $files = [];
        $skipped = [];

        foreach (file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            try {
                $data = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new BackupFailed('write_failed', 'The list of archived files is damaged.', $exception);
            }

            if (is_array($data) && is_string($data['path'] ?? null) && is_string($data['skipped'] ?? null)) {
                $skipped[] = ['path' => $data['path'], 'reason' => $data['skipped']];

                continue;
            }

            $files[] = (is_array($data) ? ArchivedFile::fromArray($data) : null)
                ?? throw new BackupFailed('write_failed', 'The list of archived files is damaged.');
        }

        return [$files, $skipped];
    }

    /**
     * @param  array<string, mixed>  $line
     *
     * @throws BackupFailed
     */
    private function append(array $line): void
    {
        $json = json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        if (@file_put_contents($this->path, $json, FILE_APPEND) !== strlen($json)) {
            throw new BackupFailed('write_failed', 'Could not write the list of archived files.');
        }

        $this->bytes += strlen($json);
    }
}
