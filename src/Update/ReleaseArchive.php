<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Jobs\BatchLimits;
use ZipArchive;

/**
 * Extracts a release archive into a staging folder, entry by entry and in
 * batches, checking each file against the signed manifest as it is
 * written: every entry must sit under the release's folder (`croon/`, or
 * `pro/` for Croon Pro), be listed, and match
 * its SHA-256 and size, so nothing the manifest does not vouch for is ever
 * written, wherever the archive came from. Entries are copied through
 * streams rather than `ZipArchive::extractTo()`, so a name can never place
 * a file outside the staging folder, and links are refused.
 */
final readonly class ReleaseArchive
{
    public function __construct(
        private string $archive,
        private ReleaseManifest $manifest,
    ) {}

    /**
     * Whether this server can extract archives.
     */
    public static function supported(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * Checks the archive's size and SHA-256 against the manifest.
     *
     * @throws UpdateFailed `archive_mismatch`
     */
    public function verify(): void
    {
        $bytes = @filesize($this->archive);
        $hash = @hash_file('sha256', $this->archive);

        if ($bytes !== $this->manifest->archiveBytes || ! is_string($hash) || ! hash_equals($this->manifest->archiveSha256, $hash)) {
            throw new UpdateFailed('archive_mismatch', 'The archive does not match its signed manifest.');
        }
    }

    /**
     * How many entries the archive has.
     *
     * @throws UpdateFailed `archive_unreadable`
     */
    public function entries(): int
    {
        $zip = $this->open();
        $count = $zip->count();
        $zip->close();

        return $count;
    }

    /**
     * Extracts entries from `$from` into `$staging` within `$limits`, and
     * returns where the next batch starts.
     *
     * @throws UpdateFailed `archive_unreadable`, `archive_mismatch`, or `write_failed`
     */
    public function extract(string $staging, int $from, BatchLimits $limits): int
    {
        $zip = $this->open();
        $index = $from;
        $done = 0;

        try {
            while ($index < $zip->count() && $limits->allows($done)) {
                $this->extractEntry($zip, $index, $staging);
                $index++;
                $done++;
            }
        } finally {
            $zip->close();
        }

        return $index;
    }

    /**
     * Checks that every file of the manifest was staged.
     *
     * @throws UpdateFailed `archive_mismatch`
     */
    public function verifyStaged(string $staging): void
    {
        foreach ($this->manifest->files as $path => [, $bytes]) {
            if (! is_file($staging . '/' . $path) || filesize($staging . '/' . $path) !== $bytes) {
                throw new UpdateFailed('archive_mismatch', sprintf('The archive lacks %s.', $path));
            }
        }
    }

    /**
     * @throws UpdateFailed
     */
    private function extractEntry(ZipArchive $zip, int $index, string $staging): void
    {
        $name = $zip->getNameIndex($index);

        $root = $this->manifest->archiveRoot();

        if (! is_string($name) || ! str_starts_with($name, $root)) {
            throw new UpdateFailed('archive_mismatch', 'The archive holds a file outside its folder.');
        }

        $path = substr($name, strlen($root));

        if ($path === '' || str_ends_with($path, '/')) {
            return;
        }

        // A link would point outside the staging folder once written.
        if ($zip->getExternalAttributesIndex($index, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX && is_int($attributes) && (($attributes >> 16) & 0o170000) === 0o120000) {
            throw new UpdateFailed('archive_mismatch', sprintf('The archive holds %s as a link.', $path));
        }

        $expected = $this->manifest->files[$path] ?? null;

        if ($expected === null || ! ReleaseManifest::isSafePath($path)) {
            throw new UpdateFailed('archive_mismatch', sprintf('The archive holds %s, which its manifest does not list.', $path));
        }

        $source = $zip->getStreamIndex($index);
        $target = $staging . '/' . $path;
        UpdateStore::ensureDirectory(dirname($target));
        $output = @fopen($target, 'wb');

        if ($source === false || $output === false) {
            throw new UpdateFailed('write_failed', sprintf('Could not extract %s.', $path));
        }

        $hash = hash_init('sha256');
        $bytes = 0;

        try {
            while (! feof($source)) {
                $chunk = fread($source, 1_048_576);

                if ($chunk === false) {
                    throw new UpdateFailed('archive_unreadable', sprintf('Could not read %s from the archive.', $path));
                }

                $bytes += strlen($chunk);

                if ($bytes > $expected[1] || fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new UpdateFailed($bytes > $expected[1] ? 'archive_mismatch' : 'write_failed', sprintf('Could not extract %s.', $path));
                }

                hash_update($hash, $chunk);
            }
        } finally {
            fclose($source);
            fclose($output);
        }

        if ($bytes !== $expected[1] || ! hash_equals($expected[0], hash_final($hash))) {
            throw new UpdateFailed('archive_mismatch', sprintf('%s does not match its signed manifest.', $path));
        }
    }

    /**
     * @throws UpdateFailed `archive_unreadable`
     */
    private function open(): ZipArchive
    {
        $zip = new ZipArchive();

        if ($zip->open($this->archive, ZipArchive::RDONLY) !== true) {
            throw new UpdateFailed('archive_unreadable', 'The release archive cannot be read.');
        }

        return $zip;
    }
}
