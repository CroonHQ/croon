<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Backups\ArchivedFile;
use Croon\Backups\BackupFailed;
use Croon\Backups\ZipEntry;
use Croon\Backups\ZipReader;
use Croon\Operations\OperationConflict;
use Croon\Validation\ValidationFailed;
use JsonException;
use SensitiveParameter;

/**
 * Reads a package with `ZipReader`, without the `zip` extension: its
 * manifest, small entries whole (settings, folders, sealed parts), the
 * JSON Lines files a part at a time from a byte offset, so a batch reads
 * as many records as its time allows and the next one goes on from where
 * it stopped, originals copied out to a file, and the sealed people and
 * secrets opened with the package's password. Only entries the manifest
 * lists are read, each checked against its size.
 *
 * Mutable by design: it holds the open archive.
 */
final class PackageReader
{
    private const int CHUNK = 262_144;

    /**
     * @param  array<string, ZipEntry>  $entries
     */
    private function __construct(
        private readonly ZipReader $zip,
        private readonly array $entries,
        public readonly PackageManifest $manifest,
    ) {}

    /**
     * @throws PackageRefused `package_invalid` when it is not a complete archive with a manifest of this format, `package_newer` when its format is a newer one
     */
    public static function open(string $path): self
    {
        try {
            $zip = ZipReader::open($path);
        } catch (BackupFailed) {
            throw new PackageRefused('package_invalid');
        }

        try {
            $entries = $zip->entries();
            $entry = $entries[PackageManifest::FILE] ?? throw new PackageRefused('package_invalid');

            return new self($zip, $entries, PackageManifest::parse($zip->contents($entry)));
        } catch (BackupFailed) {
            $zip->close();

            throw new PackageRefused('package_invalid');
        } catch (PackageRefused $exception) {
            $zip->close();

            throw $exception;
        }
    }

    /**
     * Entries the archive holds besides the manifest.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_values(array_filter(array_keys($this->entries), static fn(string $name): bool => $name !== PackageManifest::FILE));
    }

    public function has(string $path): bool
    {
        return $this->manifest->file($path) !== null && isset($this->entries[$path]);
    }

    /**
     * The problem with an entry the manifest lists, as a backup's
     * verification names it (`missing`, `size`, `checksum`,
     * `unreadable`), or null when it matches.
     */
    public function check(ArchivedFile $expected): ?string
    {
        $entry = $this->entries[$expected->path] ?? null;

        if ($entry === null) {
            return 'missing';
        }

        if ($entry->size !== $expected->size || $entry->compressedSize !== $expected->size) {
            return 'size';
        }

        $sha256 = hash_init('sha256');
        $crc = hash_init('crc32b');

        try {
            $this->zip->read($entry, static function (string $chunk) use ($sha256, $crc): void {
                hash_update($sha256, $chunk);
                hash_update($crc, $chunk);
            });
        } catch (BackupFailed) {
            return 'unreadable';
        }

        return hash_final($sha256) === $expected->sha256 && (int) hexdec(hash_final($crc)) === $entry->crc ? null : 'checksum';
    }

    /**
     * The whole of a small entry.
     *
     * @throws PackageRefused `package_invalid` when it is missing or unreadable
     */
    public function contents(string $path): string
    {
        try {
            return $this->zip->contents($this->entry($path));
        } catch (BackupFailed) {
            throw new PackageRefused('package_invalid');
        }
    }

    /**
     * A small entry's JSON.
     *
     * @throws PackageRefused `package_invalid`
     */
    public function json(string $path): mixed
    {
        try {
            return json_decode($this->contents($path), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PackageRefused('package_invalid');
        }
    }

    /**
     * Up to `$limit` lines of a JSON Lines entry from byte `$from`,
     * decoded, each with the offset just after it; `done` once the entry
     * has no more.
     *
     * @return array{lines: list<array{data: mixed, end: int}>, done: bool}
     *
     * @throws PackageRefused `package_invalid` for an entry that is missing, unreadable, or not JSON Lines
     */
    public function lines(string $path, int $from, int $limit): array
    {
        $entry = $this->entry($path);
        $lines = [];
        $buffer = '';
        $position = $from;

        try {
            while (count($lines) < $limit && $position + strlen($buffer) < $entry->size) {
                $buffer .= $this->zip->readPart($entry, $position + strlen($buffer), self::CHUNK);

                while (count($lines) < $limit && ($newline = strpos($buffer, "\n")) !== false) {
                    $position += $newline + 1;
                    $lines[] = ['data' => json_decode(substr($buffer, 0, $newline), true, 512, JSON_THROW_ON_ERROR), 'end' => $position];
                    $buffer = substr($buffer, $newline + 1);
                }
            }
        } catch (BackupFailed|JsonException) {
            throw new PackageRefused('package_invalid');
        }

        if (count($lines) < $limit && trim($buffer) !== '') {
            throw new PackageRefused('package_invalid');
        }

        return ['lines' => $lines, 'done' => count($lines) < $limit || $position >= $entry->size];
    }

    /**
     * Copies an entry out to `$target`, chunk by chunk.
     *
     * @throws PackageRefused `package_invalid` when it is missing or unreadable
     * @throws BackupFailed `write_failed` when the copy cannot be written
     */
    public function extract(string $path, string $target): void
    {
        $out = @fopen($target, 'wb');

        if ($out === false) {
            throw new BackupFailed('write_failed', 'Could not copy a file out of the package.');
        }

        try {
            $this->zip->read($this->entry($path), static function (string $chunk) use ($out): void {
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new BackupFailed('write_failed', 'Could not copy a file out of the package.');
                }
            });
        } catch (BackupFailed $exception) {
            throw $exception->reason === 'write_failed' ? $exception : new PackageRefused('package_invalid');
        } finally {
            fclose($out);
        }
    }

    /**
     * The people and secrets among `$parts`, opened with `$password`; none
     * when no part is sealed.
     *
     * @param  list<PackagePart>  $parts
     * @return array<string, array<mixed>> by part
     *
     * @throws OperationConflict `package_password`, `encryption_unavailable`
     * @throws ValidationFailed `password` → `required`
     */
    public function openSealed(array $parts, #[SensitiveParameter] ?string $password): array
    {
        $private = array_values(array_filter($parts, static fn(PackagePart $part): bool => $part->isPrivate()));

        if ($private === []) {
            return [];
        }

        if ($password === null || $password === '') {
            throw new ValidationFailed(['password' => 'required']);
        }

        $box = $this->manifest->encryption ?? throw new OperationConflict('package_password');

        if (! PasswordBox::available()) {
            throw new OperationConflict('encryption_unavailable');
        }

        $key = $box->key($password);
        $opened = [];

        try {
            foreach ($private as $part) {
                $plain = PasswordBox::open($this->contents($part->privateFile()), $key) ?? throw new OperationConflict('package_password');

                try {
                    $data = json_decode($plain, true, 64, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new OperationConflict('package_password');
                }

                $opened[$part->value] = is_array($data) ? $data : [];
            }
        } finally {
            sodium_memzero($key);
        }

        return $opened;
    }

    public function close(): void
    {
        $this->zip->close();
    }

    /**
     * @throws PackageRefused `package_invalid`
     */
    private function entry(string $path): ZipEntry
    {
        $listed = $this->manifest->file($path);
        $entry = $this->entries[$path] ?? null;

        if ($listed === null || $entry === null || $entry->size !== $listed->size) {
            throw new PackageRefused('package_invalid');
        }

        return $entry;
    }
}
