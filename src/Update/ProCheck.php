<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Support\Timestamp;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The outcome of one check for a Pro release: when it ran, the contract of
 * the Croon it ran for, and either the release the license key offers,
 * with its signed manifest already verified, or none, or why the check
 * failed (`error`). Kept in
 * `storage/pro-update/check.json`.
 */
final readonly class ProCheck
{
    public function __construct(
        public DateTimeImmutable $checkedAt,
        public int $contract,
        public ?FeedRelease $release = null,
        public ?string $envelope = null,
        public ?ReleaseManifest $manifest = null,
        public ?string $error = null,
    ) {}

    /**
     * Reads a stored check, verifying its manifest again; one that no
     * longer verifies reads as no check.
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

        $contract = $data['contract'] ?? null;

        // A check kept before the contract was says nothing of it: as none.
        if (! is_int($contract)) {
            return null;
        }

        if (is_string($data['error'] ?? null)) {
            return new self($checkedAt, $contract, error: $data['error']);
        }

        $release = $data['release'] ?? null;
        $envelope = $data['envelope'] ?? null;

        if ($release === null) {
            return new self($checkedAt, $contract);
        }

        if (! is_array($release) || ! is_string($release['version'] ?? null) || ! is_string($release['manifest'] ?? null) || ! is_string($release['archive'] ?? null) || ! is_string($envelope)) {
            return null;
        }

        try {
            $manifest = $signature->verify($envelope, ReleaseManifest::PRO_PRODUCT);
        } catch (UpdateFailed) {
            return null;
        }

        return new self($checkedAt, $contract, new FeedRelease($release['version'], $release['manifest'], $release['archive']), $envelope, $manifest);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'checkedAt' => Timestamp::format($this->checkedAt),
            'contract' => $this->contract,
            'error' => $this->error,
            'release' => $this->release === null ? null : [
                'version' => $this->release->version,
                'manifest' => $this->release->manifestUrl,
                'archive' => $this->release->archiveUrl,
            ],
            'envelope' => $this->envelope,
        ];
    }
}
