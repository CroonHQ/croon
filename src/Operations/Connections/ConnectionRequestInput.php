<?php

declare(strict_types=1);

namespace Croon\Operations\Connections;

use Croon\Auth\DestructiveCalls;

/**
 * Validated input of `connections.prepare` and `connections.authorize`:
 * what a client sent to the authorization page and, to authorize, what
 * the person chose.
 */
final readonly class ConnectionRequestInput
{
    public function __construct(
        public string $clientId,
        public string $redirectUri,
        public string $codeChallenge,
        public string $state,
        public string $resource,
        public string $role = '',
        public DestructiveCalls $destructive = DestructiveCalls::Ask,
    ) {}
}
