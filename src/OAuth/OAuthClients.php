<?php

declare(strict_types=1);

namespace Croon\OAuth;

use Croon\Auth\SecretToken;
use Croon\Database\Connection;
use Croon\Support\Timestamp;
use Croon\Webhooks\UnsafeDestination;
use Croon\Webhooks\UrlGuard;
use DateTimeImmutable;

/**
 * The OAuth clients this installation knows. A client either registered
 * here (dynamic registration, for agents that still need it) and got an
 * ID, or names as its ID the HTTPS address of a metadata document, which
 * is read through the URL guard, never from a private network, and kept
 * for a while so that not every request fetches it.
 */
final readonly class OAuthClients
{
    public const string ID_PREFIX = 'crcl_';

    public const int NAME_MAX_LENGTH = 100;

    public const int MAX_REDIRECT_URIS = 10;

    /** Clients kept when nothing uses them: the oldest go when there are more. */
    public const int MAX_KEPT = 500;

    /** Characters a client's name may not hold: controls, private use, and those that set the direction of text. */
    private const string UNREADABLE = '/[\p{Cc}\p{Co}\p{Cs}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** How long a metadata document is trusted before it is read again, in seconds. */
    private const int DOCUMENT_LIFETIME = 3600;

    public function __construct(
        private Connection $connection,
        private UrlGuard $guard,
        private ClientDocuments $documents,
    ) {}

    /**
     * Registers a client under a new ID.
     *
     * @param  list<string>  $redirectUris
     */
    public function register(string $name, array $redirectUris, DateTimeImmutable $now): OAuthClient
    {
        $client = self::client(SecretToken::generate(self::ID_PREFIX), $name, $redirectUris);
        $this->save($client, 'registered', $now, null);

        return $client;
    }

    /**
     * The client `$clientId` names, as a person is asked to connect it:
     * null for an unknown ID, or a metadata document that cannot be read
     * or is not that client's. A document is read again once what is
     * kept of it is an hour old. Only a signed-in person's request gets
     * here, so nobody else makes this installation fetch anything, and
     * before its operation's transaction begins, so none stays open
     * while a document is read.
     */
    public function find(string $clientId, DateTimeImmutable $now): ?OAuthClient
    {
        $row = $this->row($clientId);
        $fresh = $row !== null
            && (($row['kind'] ?? null) === 'registered'
                || (is_string($row['fetched_at'] ?? null) && Timestamp::parse($row['fetched_at'])->getTimestamp() + self::DOCUMENT_LIFETIME > $now->getTimestamp()));

        if ($fresh) {
            return self::fromRow($clientId, $row);
        }

        if (str_starts_with($clientId, self::ID_PREFIX)) {
            return null;
        }

        $client = $this->fromDocument($clientId);

        if ($client !== null) {
            $this->save($client, 'document', $now, $now);
        }

        return $client;
    }

    /**
     * The client `$clientId` names, as it is kept here: for the token
     * endpoint, which anyone may call, so it reads no document and knows
     * only clients a person was already asked about.
     */
    public function known(string $clientId): ?OAuthClient
    {
        $row = $this->row($clientId);

        return $row === null ? null : self::fromRow($clientId, $row);
    }

    /**
     * What a client must say of itself: a name of one line and a few
     * addresses to be sent back to. Codes by key for what is wrong.
     *
     * @param  array<mixed>  $metadata
     * @return array<string, string>
     */
    public static function errors(array $metadata): array
    {
        $name = $metadata['client_name'] ?? null;
        $uris = $metadata['redirect_uris'] ?? null;
        $errors = [];

        // A name must read as it is written: no control characters, and none
        // that reorder the text around them.
        if (! is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > self::NAME_MAX_LENGTH || preg_match(self::UNREADABLE, $name) !== 0) {
            $errors['client_name'] = 'invalid';
        }

        if (! is_array($uris) || $uris === [] || ! array_is_list($uris) || count($uris) > self::MAX_REDIRECT_URIS
            || array_filter($uris, static fn(mixed $uri): bool => ! is_string($uri) || ! RedirectUri::valid($uri)) !== []) {
            $errors['redirect_uris'] = 'invalid';
        }

        return $errors;
    }

    /**
     * The client a metadata document describes: an HTTPS address with a
     * path, answering JSON that names that same address as its
     * `client_id`.
     */
    private function fromDocument(string $url): ?OAuthClient
    {
        $path = parse_url($url, PHP_URL_PATH);

        if (! str_starts_with($url, 'https://') || ! is_string($path) || $path === '' || $path === '/' || strlen($url) > RedirectUri::MAX_LENGTH) {
            return null;
        }

        try {
            $body = $this->documents->fetch($url, $this->guard->address($url, allowPrivateNetwork: false));
        } catch (UnsafeDestination) {
            return null;
        }

        $metadata = $body === null ? null : json_decode($body, true);

        if (! is_array($metadata) || ($metadata['client_id'] ?? null) !== $url || self::errors($metadata) !== []) {
            return null;
        }

        return self::client(
            $url,
            is_string($metadata['client_name'] ?? null) ? $metadata['client_name'] : '',
            array_values(array_filter(is_array($metadata['redirect_uris'] ?? null) ? $metadata['redirect_uris'] : [], is_string(...))),
        );
    }

    /**
     * @param  list<string>  $redirectUris
     */
    private static function client(string $clientId, string $name, array $redirectUris): OAuthClient
    {
        return new OAuthClient(OAuthClient::keyOf($clientId), $clientId, trim($name), $redirectUris);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function row(string $clientId): ?array
    {
        return $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('oauth_clients') . ' WHERE id = :id',
            ['id' => OAuthClient::keyOf($clientId)],
        )[0] ?? null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function fromRow(string $clientId, array $row): OAuthClient
    {
        $uris = json_decode(is_string($row['redirect_uris'] ?? null) ? $row['redirect_uris'] : '[]', true);

        return self::client($clientId, is_string($row['name'] ?? null) ? $row['name'] : '', is_array($uris) ? array_values(array_filter($uris, is_string(...))) : []);
    }

    /**
     * Keeps the clients from growing without end, since registering is
     * open to anyone: beyond the newest, a client goes, unless an agent
     * is connected through it or a code waits for it.
     */
    private function prune(): void
    {
        $table = $this->connection->table('oauth_clients');
        $this->connection->execute(
            "DELETE FROM {$table} WHERE id NOT IN (SELECT id FROM (SELECT id FROM {$table} ORDER BY created_at DESC, id DESC LIMIT " . self::MAX_KEPT . ') AS kept)'
            . ' AND id NOT IN (SELECT client_key FROM ' . $this->connection->table('agent_connections') . ')'
            . ' AND id NOT IN (SELECT client_key FROM ' . $this->connection->table('oauth_codes') . ')',
        );
    }

    private function save(OAuthClient $client, string $kind, DateTimeImmutable $now, ?DateTimeImmutable $fetchedAt): void
    {
        $this->connection->transaction(function () use ($client, $kind, $now, $fetchedAt): void {
            $table = $this->connection->table('oauth_clients');
            $this->connection->execute("DELETE FROM {$table} WHERE id = :id", ['id' => $client->key]);
            $this->connection->execute(
                "INSERT INTO {$table} (id, client_id, kind, name, redirect_uris, created_at, fetched_at)"
                . ' VALUES (:id, :client_id, :kind, :name, :redirect_uris, :created_at, :fetched_at)',
                [
                    'id' => $client->key,
                    'client_id' => $client->clientId,
                    'kind' => $kind,
                    'name' => mb_substr($client->name, 0, 191),
                    'redirect_uris' => json_encode($client->redirectUris, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'created_at' => Timestamp::format($now),
                    'fetched_at' => $fetchedAt === null ? null : Timestamp::format($fetchedAt),
                ],
            );
        });
        $this->prune();
    }
}
