<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * Whether the Pro package is loaded in this request: `absent` (there is
 * none), `loaded` (its entry registered), or `refused`, with the reason
 * the panel explains (see `ProRefused`). `contract`, of a loaded Pro, is
 * the one its signed manifest names, which updates of Croon must keep
 * offering; `extensions`, those a loaded Pro found (see `LoadsExtensions`).
 */
final readonly class ProStatus
{
    public const string ABSENT = 'absent';

    public const string LOADED = 'loaded';

    public const string REFUSED = 'refused';

    /**
     * @param  list<InstalledExtension>  $extensions
     */
    private function __construct(
        public string $state,
        public ?string $version,
        public ?int $contract,
        public ?string $reason,
        public ?Extension $extension,
        public array $extensions = [],
    ) {}

    public static function absent(): self
    {
        return new self(self::ABSENT, null, null, null, null);
    }

    public static function loaded(string $version, int $contract, Extension $extension): self
    {
        return new self(self::LOADED, $version, $contract, null, $extension);
    }

    public static function refused(ProRefused $refused): self
    {
        return new self(self::REFUSED, $refused->version, null, $refused->reason, null);
    }

    /**
     * This loaded Pro with the extensions it found, as they registered.
     *
     * @param  list<InstalledExtension>  $extensions
     */
    public function withExtensions(array $extensions): self
    {
        return new self($this->state, $this->version, $this->contract, $this->reason, $this->extension, $extensions);
    }

    /**
     * As the panel reads it: null without Pro, else whether it loaded,
     * its version, why it did not, and its extensions.
     *
     * @return array{loaded: bool, version: string|null, reason: string|null, extensions: list<array{name: string, version: string|null, loaded: bool, reason: string|null}>}|null
     */
    public function toArray(): ?array
    {
        return $this->state === self::ABSENT ? null : [
            'loaded' => $this->state === self::LOADED,
            'version' => $this->version,
            'reason' => $this->reason,
            'extensions' => array_map(static fn(InstalledExtension $extension): array => $extension->toArray(), $this->extensions),
        ];
    }
}
