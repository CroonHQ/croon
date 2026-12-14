<?php

declare(strict_types=1);

namespace Croon\Operations\Connections;

use Croon\OAuth\OAuthClient;

/**
 * An authorization request this installation can answer: its validated
 * input and the client it comes from, found before the operation's
 * transaction began.
 */
final readonly class ConnectionRequest
{
    public function __construct(
        public ConnectionRequestInput $input,
        public OAuthClient $client,
    ) {}
}
