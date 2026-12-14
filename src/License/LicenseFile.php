<?php

declare(strict_types=1);

namespace Croon\License;

use JsonException;

/**
 * `storage/license.json`, where the installation keeps its Pro license
 * (`License`). The storage folder is never served and export packages
 * never carry it, so the key and the token stay on this server. Pro reads
 * the token from here on each request.
 */
final readonly class LicenseFile
{
    public function __construct(private string $path) {}

    public function read(): ?License
    {
        if (! is_file($this->path) || ! is_readable($this->path)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($this->path), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? License::fromArray(array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY)) : null;
    }

    /**
     * Writes the license atomically, through a temporary file beside it,
     * readable by the owner only where the host allows it.
     *
     * @throws LicenseFailed `write_failed`
     */
    public function write(License $license): void
    {
        $partial = $this->path . '.' . bin2hex(random_bytes(4)) . '.part';
        $contents = json_encode($license->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

        if (@file_put_contents($partial, $contents) === false) {
            throw new LicenseFailed('write_failed', false, 'Could not write storage/license.json.');
        }

        if (function_exists('chmod')) {
            @chmod($partial, 0o600);
        }

        if (! @rename($partial, $this->path)) {
            if (is_file($partial)) {
                unlink($partial);
            }

            throw new LicenseFailed('write_failed', false, 'Could not write storage/license.json.');
        }
    }

    public function delete(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }
}
