<?php

declare(strict_types=1);

namespace Croon\OAuth;

use Croon\Auth\DestructiveCalls;
use Croon\Auth\SecretToken;
use Croon\Database\Connection;
use Croon\Support\Timestamp;
use DateTimeImmutable;

/**
 * The codes a person's consent turns into, which the client exchanges for
 * tokens. A code is stored by its hash, lasts a minute, works once, and
 * only for the client and address it was issued to, with the verifier
 * whose SHA-256 the client sent as its challenge (PKCE).
 */
final readonly class AuthorizationCodes
{
    public const string PREFIX = 'crac_';

    /** How long a client has to exchange a code, in seconds. */
    private const int LIFETIME = 60;

    public function __construct(private Connection $connection) {}

    public function issue(OAuthClient $client, string $redirectUri, string $codeChallenge, string $userId, string $role, DestructiveCalls $destructive, DateTimeImmutable $now): string
    {
        $code = SecretToken::generate(self::PREFIX);
        $table = $this->connection->table('oauth_codes');
        $this->connection->execute("DELETE FROM {$table} WHERE expires_at <= :now", ['now' => Timestamp::format($now)]);
        $this->connection->execute(
            "INSERT INTO {$table} (code_hash, client_key, redirect_uri, code_challenge, user_id, role, destructive, expires_at)"
            . ' VALUES (:code_hash, :client_key, :redirect_uri, :code_challenge, :user_id, :role, :destructive, :expires_at)',
            [
                'code_hash' => SecretToken::hash($code),
                'client_key' => $client->key,
                'redirect_uri' => $redirectUri,
                'code_challenge' => $codeChallenge,
                'user_id' => $userId,
                'role' => $role,
                'destructive' => $destructive->value,
                'expires_at' => Timestamp::format($now->modify(sprintf('+%d seconds', self::LIFETIME))),
            ],
        );

        return $code;
    }

    /**
     * What a code granted, once: null when it does not exist, lapsed, was
     * used, or is presented by another client, for another address, or
     * without the right verifier. A code is spent by any attempt.
     *
     * @return array{userId: string, role: string, destructive: DestructiveCalls}|null
     */
    public function redeem(string $code, OAuthClient $client, string $redirectUri, string $codeVerifier, DateTimeImmutable $now): ?array
    {
        $table = $this->connection->table('oauth_codes');
        $hash = SecretToken::hash($code);

        $row = $this->connection->fetchAll("SELECT * FROM {$table} WHERE code_hash = :hash", ['hash' => $hash])[0] ?? null;

        // Deleting it is what spends it: of two requests with one code, one deletes.
        if ($row === null || $this->connection->execute("DELETE FROM {$table} WHERE code_hash = :hash", ['hash' => $hash]) !== 1) {
            return null;
        }

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');
        $destructive = DestructiveCalls::tryFrom(is_string($row['destructive'] ?? null) ? $row['destructive'] : '');
        $valid = ($row['client_key'] ?? null) === $client->key
            && ($row['redirect_uri'] ?? null) === $redirectUri
            && is_string($row['code_challenge'] ?? null) && hash_equals($row['code_challenge'], $challenge)
            && is_string($row['expires_at'] ?? null) && $row['expires_at'] > Timestamp::format($now)
            && is_string($row['user_id'] ?? null) && is_string($row['role'] ?? null) && $destructive !== null;

        return $valid ? ['userId' => $row['user_id'], 'role' => $row['role'], 'destructive' => $destructive] : null;
    }
}
