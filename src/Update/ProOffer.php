<?php

declare(strict_types=1);

namespace Croon\Update;

/**
 * The Croon Pro release the kept license key offers for another contract
 * than this Croon's: its version, or why there is none (`no_license`,
 * `no_release` when the license covers none, or why the license service
 * did not say). An update that leaves the loaded Pro behind needs one.
 */
final readonly class ProOffer
{
    public function __construct(
        public ?string $version,
        public ?string $error = null,
    ) {}

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $version = is_string($data['version'] ?? null) ? $data['version'] : null;

        return new self($version, is_string($data['error'] ?? null) ? $data['error'] : ($version === null ? 'no_release' : null));
    }

    /**
     * @return array{version: string|null, error: string|null}
     */
    public function toArray(): array
    {
        return ['version' => $this->version, 'error' => $this->error];
    }
}
