<?php

declare(strict_types=1);

namespace Croon\Packages;

/**
 * What an export holds: its type, and whether it carries the media
 * library's originals, the records of models with personal data, and, in
 * a complete package only, people and secrets (sealed with the package's
 * password) and the signed Croon release that installs a new server from
 * it (`release`). Kept as the export job's input; the password never is.
 */
final readonly class PackageOptions
{
    public function __construct(
        public PackageType $type,
        public bool $media = true,
        public bool $users = false,
        public bool $secrets = false,
        public bool $personalData = false,
        public bool $release = false,
    ) {}

    /**
     * @param  array<mixed>  $data  as `toArray()` wrote it
     */
    public static function fromArray(array $data): self
    {
        return new self(
            PackageType::tryFrom(is_string($data['type'] ?? null) ? $data['type'] : '') ?? PackageType::Project,
            ($data['media'] ?? null) === true,
            ($data['users'] ?? null) === true,
            ($data['secrets'] ?? null) === true,
            ($data['personalData'] ?? null) === true,
            ($data['release'] ?? null) === true,
        );
    }

    /**
     * Whether it is made with a password: every complete package is, since
     * one can start a new installation, where the password shows that the
     * person installing is the one who made it.
     */
    public function needsPassword(): bool
    {
        return $this->type === PackageType::Complete;
    }

    /**
     * @return array{type: string, media: bool, users: bool, secrets: bool, personalData: bool, release: bool}
     */
    public function toArray(): array
    {
        return ['type' => $this->type->value, 'media' => $this->media, 'users' => $this->users, 'secrets' => $this->secrets, 'personalData' => $this->personalData, 'release' => $this->release];
    }
}
