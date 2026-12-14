<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Jobs\BatchLimits;

/**
 * Downloads an archive of a known size in ranges, batch by batch, for the
 * jobs that install a release of Croon or of Pro. Each answer is written to
 * a part file, capped at the archive's size, and appended to the archive
 * only when it is the range asked for; a server that ignores ranges sends
 * the whole archive, which then replaces it.
 */
final readonly class RangedDownload
{
    public function __construct(
        private HttpClient $http,
        private int $chunkBytes,
    ) {}

    /**
     * Downloads from byte `$bytes` on, within `$limits`, and returns how
     * many bytes of the archive are there now.
     *
     * @throws UpdateFailed `download_failed`, `write_failed`, `unreachable`, or `too_large`
     */
    public function advance(string $url, string $path, int $bytes, int $total, BatchLimits $limits): int
    {
        $part = $path . '.part';
        UpdateStore::ensureDirectory(dirname($path));
        $done = 0;

        while ($bytes < $total && $limits->allows($done)) {
            $to = min($bytes + $this->chunkBytes, $total) - 1;
            $status = $this->http->download($url, $part, $total, $bytes, $to);
            clearstatcache(true, $part);
            $received = is_file($part) ? (int) filesize($part) : 0;

            if ($status === 206 && $received > 0 && $received <= $to - $bytes + 1) {
                self::append($part, $path, $bytes);
                $bytes += $received;
            } elseif ($status === 200 && $received === $total) {
                if (! @rename($part, $path)) {
                    throw new UpdateFailed('write_failed', 'Could not write the archive.');
                }

                $bytes = $total;
            } else {
                throw new UpdateFailed('download_failed', sprintf('The archive answered HTTP %d with %d bytes.', $status, $received));
            }

            $done++;
        }

        return $bytes;
    }

    /**
     * Writes `$part` into `$archive` at `$offset`, cutting off whatever a
     * batch that failed after the last save wrote past it.
     *
     * @throws UpdateFailed `write_failed`
     */
    private static function append(string $part, string $archive, int $offset): void
    {
        $source = @fopen($part, 'rb');
        $target = @fopen($archive, 'c+b');

        try {
            if ($source === false || $target === false || ! ftruncate($target, max(0, $offset)) || fseek($target, $offset) !== 0 || stream_copy_to_stream($source, $target) === false) {
                throw new UpdateFailed('write_failed', 'Could not write the archive.');
            }
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }

            if (is_resource($target)) {
                fclose($target);
            }
        }
    }
}
