<?php

declare(strict_types=1);

namespace Croon\License;

use Croon\Support\Timestamp;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The installation's Pro license as `storage/license.json` keeps it: the
 * key, the activation token the license service last signed (null while
 * the license has no domain, or once the service refused the key), the
 * domains it covers, when the service last answered, and why the last
 * attempt to reach it failed, if it did.
 */
final readonly class License
{
    /**
     * @param  list<string>  $domains
     */
    public function __construct(
        public string $key,
        public ?string $token,
        public array $domains,
        public DateTimeImmutable $checkedAt,
        public ?string $error = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $key = $data['key'] ?? null;
        $token = $data['token'] ?? null;
        $domains = $data['domains'] ?? [];
        $error = $data['error'] ?? null;

        if (! is_string($key) || $key === '' || ($token !== null && ! is_string($token)) || ($error !== null && ! is_string($error)) || ! is_array($domains)) {
            return null;
        }

        try {
            $checkedAt = Timestamp::parse(is_string($data['checkedAt'] ?? null) ? $data['checkedAt'] : '');
        } catch (InvalidArgumentException) {
            return null;
        }

        return new self($key, $token, array_values(array_filter($domains, is_string(...))), $checkedAt, $error);
    }

    /**
     * @return array{key: string, token: string|null, domains: list<string>, checkedAt: string, error: string|null}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'token' => $this->token,
            'domains' => $this->domains,
            'checkedAt' => Timestamp::format($this->checkedAt),
            'error' => $this->error,
        ];
    }

    /**
     * As the panel shows it: the key's last four characters only, since
     * the key downloads Pro and is never shown whole again.
     *
     * @return array{key: string, activated: bool, domains: list<string>, checkedAt: string, error: string|null}
     */
    public function present(): array
    {
        return [
            'key' => '…' . substr($this->key, -4),
            'activated' => $this->token !== null,
            'domains' => $this->domains,
            'checkedAt' => $this->checkedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'error' => $this->error,
        ];
    }
}
