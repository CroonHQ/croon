<?php

declare(strict_types=1);

namespace Croon\OAuth;

/**
 * Reads the metadata document a client names as its ID. Croon's own
 * interface, so tests answer from memory and the transport can change.
 */
interface ClientDocuments
{
    /** A document larger than this is not one of ours to read. */
    public const int MAX_BYTES = 65_536;

    /**
     * The body of `$url`, fetched from `$address` (the IP address the URL
     * guard checked, so DNS cannot answer differently in between) without
     * following redirects; null when it does not answer 200 in time or is
     * too large.
     */
    public function fetch(string $url, string $address): ?string;
}
