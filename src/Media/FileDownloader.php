<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * Fetches a file from an address into a file on the server. Croon's own
 * interface, so tests answer from a fake and the transport can change
 * without touching what decides where Croon may connect (`RemoteFiles`).
 */
interface FileDownloader
{
    /**
     * GETs `$url` into `$path`, replacing it, connecting to `$address` (the
     * IP address the URL guard checked, so DNS cannot answer differently
     * in between) and never following a redirect, which is answered as
     * `redirect` for the caller to check first. Stops past `$maxBytes`.
     */
    public function download(string $url, string $address, string $path, int $maxBytes, int $timeoutSeconds): Download;
}
