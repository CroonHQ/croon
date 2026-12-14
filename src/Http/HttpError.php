<?php

declare(strict_types=1);

namespace Croon\Http;

use RuntimeException;

/**
 * Thrown by controllers to answer with a problem response. The detail is
 * shown to the client, so it must never contain internal information.
 */
final class HttpError extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extensions  extra problem members
     */
    public function __construct(
        public readonly int $status,
        public readonly ?string $detail = null,
        public readonly array $extensions = [],
    ) {
        parent::__construct($detail ?? 'HTTP error ' . $status);
    }
}
