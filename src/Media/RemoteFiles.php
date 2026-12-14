<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Validation\ValidationFailed;
use Croon\Webhooks\UnsafeDestination;
use Croon\Webhooks\UrlGuard;

/**
 * Files fetched from a public address into a finished upload, so that
 * one becomes an asset through the same checks as a file a client sent.
 * The server makes the request, so it could be turned against its own
 * network (server-side request forgery): only HTTPS addresses that
 * resolve to the public internet are fetched, as the URL guard decides
 * for webhooks, and each redirect is checked the same way before it is
 * followed. A download is one request of the client, so it has the time
 * shared hosting gives one: a file that does not arrive in
 * `TIMEOUT_SECONDS` is refused, and is uploaded in chunks instead.
 */
final readonly class RemoteFiles
{
    /** Seconds a file has to arrive, redirects included. */
    public const int TIMEOUT_SECONDS = 20;

    public const int MAX_REDIRECTS = 3;

    /** The name of a file whose address gives none. */
    private const string UNNAMED = 'file';

    public function __construct(
        private ChunkedUploads $uploads,
        private UrlGuard $guard,
        private FileDownloader $downloader,
    ) {}

    /**
     * A finished upload of the file at `$url`, of at most `$maxBytes`,
     * named `$name` or, without one, as the address names it.
     *
     * @throws ValidationFailed `url` → `invalid`, `https_required`, `credentials`, `unresolvable`,
     *                          `private_network`, `unreachable`, `timeout`, `no_http_client`,
     *                          `too_many_redirects`, `unavailable` (an answer other than 200),
     *                          `empty`, `too_large`; `name` → as `ChunkedUploads::start()`
     */
    public function fetch(string $url, ?string $name, string $actorId, int $maxBytes): Upload
    {
        return $this->uploads->received($name ?? self::nameOf($url), $actorId, $maxBytes, function (string $path) use ($url, $maxBytes): void {
            $this->download($url, $path, $maxBytes);
            clearstatcache(true, $path);

            if (! is_file($path) || filesize($path) === 0) {
                throw new ValidationFailed(['url' => 'empty']);
            }
        });
    }

    /**
     * @throws ValidationFailed
     */
    private function download(string $url, string $path, int $maxBytes): void
    {
        $deadline = hrtime(true) + self::TIMEOUT_SECONDS * 1_000_000_000;

        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            // Looking the host up takes from the same time.
            $address = $this->address($url);
            $remaining = intdiv($deadline - hrtime(true), 1_000_000_000);

            if ($remaining < 1) {
                throw new ValidationFailed(['url' => 'timeout']);
            }

            $download = $this->downloader->download($url, $address, $path, $maxBytes, $remaining);

            if ($download->error !== null) {
                throw new ValidationFailed(['url' => $download->error]);
            }

            if ($download->redirect === null) {
                if ($download->status !== 200) {
                    throw new ValidationFailed(['url' => 'unavailable']);
                }

                return;
            }

            $url = $download->redirect;
        }

        throw new ValidationFailed(['url' => 'too_many_redirects']);
    }

    /**
     * The public IP address to connect to for `$url`, which must be HTTPS.
     *
     * @throws ValidationFailed
     */
    private function address(string $url): string
    {
        try {
            $address = $this->guard->address($url, false);
        } catch (UnsafeDestination $exception) {
            throw new ValidationFailed(['url' => $exception->reason]);
        }

        // The guard lets plain HTTP through for this machine, which a webhook may call.
        if (stripos($url, 'https://') !== 0) {
            throw new ValidationFailed(['url' => 'https_required']);
        }

        return $address;
    }

    /**
     * The file name at the end of the address's path.
     */
    private static function nameOf(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $name = is_string($path) ? rawurldecode(basename($path)) : '';
        $name = mb_check_encoding($name, 'UTF-8') ? trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $name)) : '';

        return $name === '' ? self::UNNAMED : mb_substr($name, 0, ChunkedUploads::NAME_MAX_LENGTH);
    }
}
