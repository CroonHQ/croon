<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Support\Timestamp;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The outcome of one check for updates: when it ran and either the
 * release offered with its signed manifest, already verified, or why the
 * check failed (`error`); the version of a newer major the loaded Pro
 * keeps it from (`heldBack`), with the outcome for that release (`next`)
 * and the Pro release the key offers for it (`pro`, set only on `next`);
 * and the contract of the loaded Pro, which the check is only good for
 * (`proContract`). Kept in `storage/update/check.json`.
 */
final readonly class UpdateCheck
{
    public function __construct(
        public DateTimeImmutable $checkedAt,
        public ?FeedRelease $release = null,
        public ?string $envelope = null,
        public ?ReleaseManifest $manifest = null,
        public ?string $error = null,
        public ?string $heldBack = null,
        public ?int $proContract = null,
        public ?self $next = null,
        public ?ProOffer $pro = null,
    ) {}

    /**
     * The outcome that names `$version`: this one, or the newer major's.
     */
    public function naming(string $version): ?self
    {
        return $this->manifest?->version === $version ? $this : $this->next?->naming($version);
    }

    /**
     * Reads a stored check, verifying its manifest again; a manifest that
     * no longer verifies (the trusted keys changed) reads as no check.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, ReleaseSignature $signature): ?self
    {
        try {
            $checkedAt = Timestamp::parse(is_string($data['checkedAt'] ?? null) ? $data['checkedAt'] : '');
        } catch (InvalidArgumentException) {
            return null;
        }

        $proContract = is_int($data['proContract'] ?? null) ? $data['proContract'] : null;

        if (is_string($data['error'] ?? null)) {
            return new self($checkedAt, error: $data['error'], proContract: $proContract);
        }

        $heldBack = is_string($data['heldBack'] ?? null) && ReleaseManifest::isVersion($data['heldBack']) ? $data['heldBack'] : null;

        $next = is_array($data['next'] ?? null) ? self::fromArray(array_filter($data['next'], is_string(...), ARRAY_FILTER_USE_KEY), $signature) : null;
        $pro = is_array($data['pro'] ?? null) ? ProOffer::fromArray($data['pro']) : null;

        // A check that found no release for this major names only the newer one.
        if (! is_array($data['release'] ?? null)) {
            return $heldBack === null ? null : new self($checkedAt, heldBack: $heldBack, proContract: $proContract, next: $next);
        }

        $release = $data['release'];
        $envelope = $data['envelope'] ?? null;

        if (! is_string($release['version'] ?? null) || ! is_string($release['manifest'] ?? null) || ! is_string($release['archive'] ?? null) || ! is_string($envelope)) {
            return null;
        }

        try {
            $manifest = $signature->verify($envelope);
        } catch (UpdateFailed) {
            return null;
        }

        return new self($checkedAt, new FeedRelease($release['version'], $release['manifest'], $release['archive']), $envelope, $manifest, heldBack: $heldBack, proContract: $proContract, next: $next, pro: $pro);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'checkedAt' => Timestamp::format($this->checkedAt),
            'error' => $this->error,
            'release' => $this->release === null ? null : [
                'version' => $this->release->version,
                'manifest' => $this->release->manifestUrl,
                'archive' => $this->release->archiveUrl,
            ],
            'envelope' => $this->envelope,
            'heldBack' => $this->heldBack,
            'proContract' => $this->proContract,
            'next' => $this->next?->toArray(),
            'pro' => $this->pro?->toArray(),
        ];
    }
}
