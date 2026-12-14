<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * What one request for a file got: the status code, and where the server
 * sent the client instead (`redirect`, an absolute URL) when it did; or
 * the error that kept it from an answer: `timeout`, `unreachable`,
 * `too_large` (the body passed the limit), or `no_http_client`.
 */
final readonly class Download
{
    public function __construct(
        public ?int $status,
        public ?string $redirect = null,
        public ?string $error = null,
    ) {}
}
