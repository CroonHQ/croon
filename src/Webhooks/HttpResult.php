<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * What one request got: the status code and the start of the body, or the
 * error that kept it from getting an answer (`timeout`,
 * `connection_failed`, `no_http_client`).
 */
final readonly class HttpResult
{
    /** The response body is kept up to this many bytes. */
    public const int EXCERPT_BYTES = 1000;

    public function __construct(
        public ?int $statusCode,
        public int $durationMs,
        public string $excerpt = '',
        public ?string $error = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->error === null && $this->statusCode !== null && $this->statusCode >= 200 && $this->statusCode < 300;
    }
}
