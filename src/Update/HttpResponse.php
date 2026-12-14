<?php

declare(strict_types=1);

namespace Croon\Update;

/**
 * An answer to `HttpClient::get()`: its status and body.
 */
final readonly class HttpResponse
{
    public function __construct(
        public int $status,
        public string $body,
    ) {}

    public function isOk(): bool
    {
        return $this->status === 200;
    }
}
