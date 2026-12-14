<?php

declare(strict_types=1);

namespace Croon\Auth;

/**
 * Random bearer secrets (session cookies, API tokens). Only their SHA-256
 * hash is stored: a leaked database does not leak working credentials.
 */
final class SecretToken
{
    public static function generate(string $prefix = ''): string
    {
        return $prefix . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }
}
