<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * One extension of an installation, as Pro found it: loaded, with the
 * entry that registers it, or left out with the reason the panel explains
 * (`manifest_invalid`, `name_invalid`, `contract_mismatch`,
 * `croon_too_old`, `entry_invalid`, or `register_failed`, which Croon
 * sets when it fails as it registers). Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
final readonly class InstalledExtension
{
    private function __construct(
        public string $name,
        public ?string $version,
        public ?Extension $extension,
        public ?string $reason,
    ) {}

    public static function loaded(string $name, string $version, Extension $extension): self
    {
        return new self($name, $version, $extension, null);
    }

    /**
     * @param  string|null  $version  null when it cannot be read
     */
    public static function refused(string $name, ?string $version, string $reason): self
    {
        return new self($name, $version, null, $reason);
    }

    /**
     * As the panel reads it.
     *
     * @return array{name: string, version: string|null, loaded: bool, reason: string|null}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'version' => $this->version, 'loaded' => $this->extension !== null, 'reason' => $this->reason];
    }
}
