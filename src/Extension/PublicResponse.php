<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * What a request through `PublicHttp` got: the status code and the body,
 * or a null status when it got no answer it may read. Part of the
 * extension contract (see https://croon.dev/docs/extensions).
 */
final readonly class PublicResponse
{
    public function __construct(
        public ?int $status,
        public string $body = '',
    ) {}

    /**
     * A response without an answer: refused, unreachable, or too large.
     */
    public static function none(): self
    {
        return new self(null);
    }
}
