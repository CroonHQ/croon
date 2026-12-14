<?php

declare(strict_types=1);

namespace Croon\Update;

/**
 * The outbound HTTP the updater and the license need: small documents
 * read into memory or posted as JSON, and archives written to disk, never
 * held whole in memory. Every answer is capped, so a server cannot fill
 * the memory or the disk. Our own interface, so tests (and hosts without
 * curl) can provide another one.
 */
interface HttpClient
{
    /**
     * Fetches `$url` into memory.
     *
     * @throws UpdateFailed `unreachable` when no answer arrives; `too_large`
     *                      past `$maxBytes`
     */
    public function get(string $url, int $maxBytes): HttpResponse;

    /**
     * Sends `$body` as JSON with a POST to `$url` and reads the answer into
     * memory. Redirects are not followed, since a POST would arrive as a
     * GET or not at all.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws UpdateFailed `unreachable` when no answer arrives; `too_large`
     *                      past `$maxBytes`
     */
    public function postJson(string $url, array $body, int $maxBytes): HttpResponse;

    /**
     * Writes the body of `$url` to `$path`, replacing it, and returns the
     * status; with `$from`, asks only for the bytes from `$from` to `$to`
     * (inclusive), which a server may ignore by answering 200 with the
     * whole body.
     *
     * @throws UpdateFailed `unreachable`, `write_failed`, or `too_large` past `$maxBytes`
     */
    public function download(string $url, string $path, int $maxBytes, ?int $from = null, ?int $to = null): int;
}
