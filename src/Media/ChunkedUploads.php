<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Support\Clock;
use Croon\Support\SystemClock;
use Croon\Validation\ValidationFailed;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Files uploaded in chunks, kept in `storage/uploads-tmp/` (never served)
 * until an operation turns them into an asset: `{id}.json` says what is
 * coming and from whom, `{id}.part` holds what arrived. Each chunk must
 * start where the file ends, so a client that lost its connection asks how
 * much arrived and continues from there. Uploads untouched for a day are
 * abandoned, and removed whenever uploads are started, continued, read, or
 * finished. Each actor has at most five uploads pending, announcing at
 * most twice the largest upload in all, so nobody fills the disk with
 * unfinished files.
 */
final readonly class ChunkedUploads
{
    public const int NAME_MAX_LENGTH = 255;

    public const int MAX_PENDING = 5;

    /** Seconds after its last chunk that an unfinished upload is removed. */
    private const int ABANDONED_AFTER = 86_400;

    public function __construct(
        private string $directory,
        private Clock $clock = new SystemClock(),
    ) {}

    /**
     * Starts an upload of `$size` bytes, at most `$maxBytes`, for `$purpose`
     * (`Upload::MEDIA`, `Upload::PACKAGE`, `Upload::BACKUP`, or
     * `Upload::VALUES`), which is kept so the operation that uses it can refuse
     * one made for another. The name is kept for people to read, without control
     * and format characters (such as the bidirectional overrides that make
     * `exe.jpg` show as `gpj.exe`).
     *
     * @throws ValidationFailed `name` → `required`, `invalid`, `too_long`; `size` → `invalid`,
     *                          `too_large`, `pending_limit`; `upload` → `too_many`
     */
    public function start(string $name, int $size, string $actorId, int $maxBytes, string $purpose = Upload::MEDIA): Upload
    {
        [$name, $errors] = self::checked($name, $size, $maxBytes);

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $this->removeAbandoned();
        [$count, $bytes] = $this->pending($actorId);

        if ($count >= self::MAX_PENDING) {
            throw new ValidationFailed(['upload' => 'too_many']);
        }

        if ($bytes + $size > 2 * $maxBytes) {
            throw new ValidationFailed(['size' => 'pending_limit']);
        }

        MediaFiles::ensureDirectory($this->directory);
        $upload = new Upload(bin2hex(random_bytes(16)), $name, $size, 0, $actorId, $purpose);
        $meta = json_encode(['name' => $name, 'size' => $size, 'actor' => $actorId, 'purpose' => $purpose], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        if (file_put_contents($this->metaPath($upload->id), $meta, LOCK_EX) === false || file_put_contents($this->path($upload), '') === false) {
            throw new RuntimeException('Could not start the upload.');
        }

        return $upload;
    }

    /**
     * What is wrong with a file on the server as an upload: its name and
     * size, by the rules of `start()`; none when it would be accepted.
     *
     * @return array<string, string> `name` → `required`, `invalid`, `too_long`; `size` → `invalid`, `too_large`
     */
    public static function problems(string $path, string $name, int $maxBytes): array
    {
        return self::checked($name, is_file($path) ? (int) filesize($path) : 0, $maxBytes)[1];
    }

    /**
     * A finished upload made from a file already on the server (an asset a
     * production seeder carries), so it becomes an asset through the same
     * checks as one sent by a client: the name and size rules of `start()`,
     * then those of the media library. It does not count toward the
     * pending uploads: it is turned into an asset, which removes it, right
     * away.
     *
     * @throws ValidationFailed as `start()`
     */
    public function fromFile(string $path, string $name, string $actorId, int $maxBytes): Upload
    {
        return $this->finished($name, is_file($path) ? (int) filesize($path) : 0, $actorId, $maxBytes, static function (string $part) use ($path): void {
            if (! copy($path, $part)) {
                throw new RuntimeException(sprintf('Could not read %s.', $path));
            }
        });
    }

    /**
     * A finished upload of a file the server made (a sample image), checked
     * as `fromFile()` checks one.
     *
     * @throws ValidationFailed as `start()`
     */
    public function fromContents(string $contents, string $name, string $actorId, int $maxBytes): Upload
    {
        return $this->finished($name, strlen($contents), $actorId, $maxBytes, static function (string $part) use ($contents): void {
            if (file_put_contents($part, $contents, LOCK_EX) === false) {
                throw new RuntimeException(sprintf('Could not write %s.', $part));
            }
        });
    }

    /**
     * A finished upload of a file whose size is only known once it is
     * here (one downloaded from an address): `$write` puts it at the path
     * it is given, and it is then checked as `fromFile()` checks one.
     * Nothing stays when `$write` fails or the file is refused.
     *
     * @param  callable(string): void  $write
     *
     * @throws ValidationFailed as `start()`
     */
    public function received(string $name, string $actorId, int $maxBytes, callable $write): Upload
    {
        // The size is checked once the file arrived.
        [$name, $errors] = self::named($name);

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        MediaFiles::ensureDirectory($this->directory);
        $id = bin2hex(random_bytes(16));
        $part = $this->partPath($id);

        try {
            $write($part);
            clearstatcache(true, $part);
            $size = is_file($part) ? (int) filesize($part) : 0;
            $errors = self::checked($name, $size, $maxBytes)[1];

            if ($errors !== []) {
                throw new ValidationFailed($errors);
            }

            $meta = json_encode(['name' => $name, 'size' => $size, 'actor' => $actorId], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            if (file_put_contents($this->metaPath($id), $meta, LOCK_EX) === false) {
                throw new RuntimeException(sprintf('Could not write the upload %s.', $id));
            }
        } catch (Throwable $exception) {
            foreach ([$part, $this->metaPath($id)] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }

            throw $exception;
        }

        return new Upload($id, $name, $size, $size, $actorId);
    }

    /**
     * A finished upload of `$size` bytes, which `$write` puts at the path
     * it is given.
     *
     * @param  callable(string): void  $write
     *
     * @throws ValidationFailed as `start()`
     */
    private function finished(string $name, int $size, string $actorId, int $maxBytes, callable $write): Upload
    {
        // Before anything is written: a file too large is not copied first.
        $errors = self::checked($name, $size, $maxBytes)[1];

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $this->received($name, $actorId, $maxBytes, $write);
    }

    /**
     * An upload `$actorId` started; null when there is none, or it is
     * someone else's.
     */
    public function find(string $id, string $actorId): ?Upload
    {
        $this->removeAbandoned();

        return $this->load($id, $actorId);
    }

    private function load(string $id, string $actorId): ?Upload
    {
        if (preg_match('/^' . Upload::ID_PATTERN . '$/D', $id) !== 1 || ! is_file($this->metaPath($id))) {
            return null;
        }

        try {
            $meta = json_decode((string) file_get_contents($this->metaPath($id)), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($meta) || ! is_string($meta['name'] ?? null) || ! is_int($meta['size'] ?? null) || ($meta['actor'] ?? null) !== $actorId) {
            return null;
        }

        clearstatcache(true, $this->partPath($id));
        $received = is_file($this->partPath($id)) ? (int) filesize($this->partPath($id)) : 0;

        // An upload started before purposes were kept was one for the media library.
        $purpose = is_string($meta['purpose'] ?? null) ? $meta['purpose'] : Upload::MEDIA;

        return new Upload($id, $meta['name'], $meta['size'], $received, $actorId, $purpose);
    }

    /**
     * Adds a chunk read from `$chunk` at `$offset`, which must be where the
     * file ends now. Two requests adding to the same upload take turns.
     *
     * @throws ValidationFailed `offset` → `mismatch` (the client should ask
     *                          where to continue); `chunk` → `required`, `too_large`
     */
    public function append(Upload $upload, int $offset, string $chunk, int $chunkLimit): Upload
    {
        $bytes = is_file($chunk) ? (int) filesize($chunk) : 0;

        if ($bytes === 0) {
            throw new ValidationFailed(['chunk' => 'required']);
        }

        $handle = fopen($this->path($upload), 'ab');

        if ($handle === false) {
            throw new RuntimeException('Could not open the upload.');
        }

        try {
            flock($handle, LOCK_EX);
            clearstatcache(true, $this->path($upload));
            $received = (int) filesize($this->path($upload));

            if ($offset !== $received) {
                throw new ValidationFailed(['offset' => 'mismatch']);
            }

            if ($bytes > $chunkLimit || $received + $bytes > $upload->size) {
                throw new ValidationFailed(['chunk' => 'too_large']);
            }

            $input = fopen($chunk, 'rb');

            if ($input === false) {
                throw new RuntimeException('Could not read the chunk.');
            }

            try {
                if (stream_copy_to_stream($input, $handle) !== $bytes) {
                    throw new RuntimeException('Could not store the chunk.');
                }
            } finally {
                fclose($input);
            }

            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        // Both files count as touched, so an upload in progress is never taken for abandoned.
        touch($this->metaPath($upload->id));

        return new Upload($upload->id, $upload->name, $upload->size, $received + $bytes, $upload->actorId, $upload->purpose);
    }

    /**
     * The file as it arrived.
     */
    public function path(Upload $upload): string
    {
        return $this->partPath($upload->id);
    }

    public function remove(Upload $upload): void
    {
        $this->removeAbandoned();

        foreach ([$this->partPath($upload->id), $this->metaPath($upload->id)] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Removes uploads that received nothing for a day.
     */
    public function removeAbandoned(): void
    {
        $limit = $this->clock->now()->getTimestamp() - self::ABANDONED_AFTER;

        foreach (glob($this->directory . '/*') ?: [] as $path) {
            if (preg_match('/^' . Upload::ID_PATTERN . '\.(?:json|part)$/D', basename($path)) === 1 && filemtime($path) < $limit) {
                unlink($path);
            }
        }
    }

    /**
     * How many uploads an actor has pending, and how many bytes they announce.
     *
     * @return array{0: int, 1: int}
     */
    private function pending(string $actorId): array
    {
        $count = 0;
        $bytes = 0;

        foreach (glob($this->directory . '/*.json') ?: [] as $path) {
            $upload = $this->load(basename($path, '.json'), $actorId);

            if ($upload !== null) {
                $count++;
                $bytes += $upload->size;
            }
        }

        return [$count, $bytes];
    }

    /**
     * The name kept for people to read, without control and format
     * characters, and what is wrong with it and the size.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function checked(string $name, int $size, int $maxBytes): array
    {
        [$name, $errors] = self::named($name);

        if ($size < 1) {
            $errors['size'] = 'invalid';
        } elseif ($size > $maxBytes) {
            $errors['size'] = 'too_large';
        }

        return [$name, $errors];
    }

    /**
     * The name kept for people to read, without control and format
     * characters, and what is wrong with it.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function named(string $name): array
    {
        $valid = mb_check_encoding($name, 'UTF-8');
        $name = $valid ? trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $name)) : '';

        if ($name === '') {
            return [$name, ['name' => $valid ? 'required' : 'invalid']];
        }

        return [$name, mb_strlen($name) > self::NAME_MAX_LENGTH ? ['name' => 'too_long'] : []];
    }

    private function partPath(string $id): string
    {
        return "{$this->directory}/{$id}.part";
    }

    private function metaPath(string $id): string
    {
        return "{$this->directory}/{$id}.json";
    }
}
