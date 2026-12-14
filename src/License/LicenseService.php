<?php

declare(strict_types=1);

namespace Croon\License;

use Croon\Update\FeedRelease;
use Croon\Update\HttpClient;
use Croon\Update\ReleaseFeed;
use Croon\Update\UpdateFailed;
use JsonException;

/**
 * The client of the license service (`updates.licenses` in config.php).
 * Activating a key sends it with the host the panel was opened at, and
 * the service adds that host to the license when it has room for it;
 * renewing sends only the key, so a license's domains change only when
 * someone activates the key on purpose. Either way the service answers
 * with an activation token for the license's domains. Croon only keeps
 * the token; Pro checks it.
 *
 * `POST {url}/v1/activations` with `{"key", "host"}` and
 * `POST {url}/v1/renewals` with `{"key"}` answer 200 with
 * `{"token": string|null, "domains": [string]}`. `POST {url}/v1/pro`
 * with `{"key", "contract"}` answers 200 with `{"release": {"version",
 * "manifest", "archive"}|null}`, the Pro release the key offers for that
 * contract, its links absolute or relative to the service's address (as
 * on a web page at `{url}/`) and good for a while without the key. Each answers a 4xx with `{"error": code}` when
 * the key is refused; any other answer is the service being unavailable,
 * never a refusal.
 */
final readonly class LicenseService
{
    public const string DEFAULT_URL = 'https://licenses.croon.dev';

    private const int MAX_BYTES = 65_536;

    public function __construct(
        private HttpClient $http,
        private string $url,
    ) {}

    /**
     * Activates `$key` for `$host`, which the service adds to the license
     * when it has room for it.
     *
     * @throws LicenseFailed
     */
    public function activate(string $key, ?string $host): LicenseGrant
    {
        return $this->ask('/v1/activations', ['key' => $key, 'host' => $host]);
    }

    /**
     * A fresh token for `$key`'s domains as they are; never adds one.
     *
     * @throws LicenseFailed
     */
    public function renew(string $key): LicenseGrant
    {
        return $this->ask('/v1/renewals', ['key' => $key]);
    }

    /**
     * The Pro release `$key` offers for Croon's `$contract`, or null when
     * it offers none.
     *
     * @throws LicenseFailed
     */
    public function proRelease(string $key, int $contract): ?FeedRelease
    {
        $answer = $this->post('/v1/pro', ['key' => $key, 'contract' => $contract]);

        if (! array_key_exists('release', $answer)) {
            throw new LicenseFailed('unavailable', false, 'The license service answered something else than a Pro release.');
        }

        try {
            // Relative links are relative to the service's root.
            $release = ReleaseFeed::release($answer['release'], $this->url . '/');
        } catch (UpdateFailed) {
            $release = null;
        }

        if ($release === null && $answer['release'] !== null) {
            throw new LicenseFailed('unavailable', false, 'The license service named a Pro release that is not one.');
        }

        return $release;
    }

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws LicenseFailed
     */
    private function ask(string $path, array $body): LicenseGrant
    {
        $answer = $this->post($path, $body);
        $token = $answer['token'] ?? null;
        $domains = $answer['domains'] ?? [];

        if (($token !== null && (! is_string($token) || $token === '' || strlen($token) > 4096)) || ! is_array($domains) || ! array_is_list($domains) || array_filter($domains, static fn(mixed $domain): bool => ! is_string($domain) || preg_match('/^[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?$/D', $domain) !== 1) !== []) {
            throw new LicenseFailed('unavailable', false, 'The license service answered something else than an activation.');
        }

        /** @var list<string> $domains */
        return new LicenseGrant($token, $domains);
    }

    /**
     * Sends `$body` and reads the service's answer: a JSON object on 200,
     * its refusal on a 4xx that carries one, or the service unavailable.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws LicenseFailed
     */
    private function post(string $path, array $body): array
    {
        try {
            $response = $this->http->postJson($this->url . $path, $body, self::MAX_BYTES);
        } catch (UpdateFailed $exception) {
            throw new LicenseFailed($exception->reason === 'unreachable' ? 'unreachable' : 'unavailable', false, $exception->getMessage());
        }

        try {
            $answer = json_decode($response->body, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $answer = null;
        }

        $code = is_array($answer) && is_string($answer['error'] ?? null) && preg_match('/^[a-z_]{1,40}$/D', $answer['error']) === 1 ? $answer['error'] : null;

        // Only the service's own refusal counts against the key: a 4xx
        // page from a proxy or a misrouted address is not an answer, and a
        // timeout or a rate limit is the service's state, not the key's.
        if ($response->status >= 400 && $response->status < 500 && ! in_array($response->status, [408, 429], true) && $code !== null) {
            throw new LicenseFailed($code, true, sprintf('The license service refused the key: %s.', $code));
        }

        if (! $response->isOk() || ! is_array($answer)) {
            throw new LicenseFailed('unavailable', false, sprintf('The license service answered HTTP %d.', $response->status));
        }

        return array_filter($answer, is_string(...), ARRAY_FILTER_USE_KEY);
    }
}
