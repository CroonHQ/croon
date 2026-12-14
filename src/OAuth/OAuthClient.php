<?php

declare(strict_types=1);

namespace Croon\OAuth;

/**
 * An application that asks people to connect it, such as an agent's host:
 * its ID (one issued here on registration, or the address of its metadata
 * document), the name people are shown, and where it may be sent back.
 */
final readonly class OAuthClient
{
    /**
     * @param  string  $key  what rows refer to the client by: a hash of its ID, which may be a long address
     * @param  list<string>  $redirectUris
     */
    public function __construct(
        public string $key,
        public string $clientId,
        public string $name,
        public array $redirectUris,
    ) {}

    public static function keyOf(string $clientId): string
    {
        return hash('sha256', $clientId);
    }
}
