<?php

declare(strict_types=1);

namespace Croon\Operations\Connections;

/**
 * Validated input of `connections.revoke`.
 */
final readonly class ConnectionIdInput
{
    public function __construct(public string $id) {}
}
