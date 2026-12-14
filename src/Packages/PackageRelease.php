<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Backups\BackupFailed;
use Croon\Jobs\BatchLimits;
use Croon\Operations\OperationConflict;
use Croon\Update\HttpClient;
use Croon\Update\RangedDownload;
use Croon\Update\ReleaseFeed;
use Croon\Update\ReleaseInstaller;
use Croon\Update\ReleaseSignature;
use Croon\Update\UpdateFailed;

/**
 * The signed Croon release a complete package carries, so a new server is
 * installed from the package alone: the single-file installer finds the
 * package beside it, verifies the release with the keys it carries, as it
 * verifies one it downloads, and installs it without reaching the
 * release feed. The release is the one the feed offers this installation,
 * as the updater would (`choose()`): this version or a newer one, never an
 * older one, which could not read the package. It is downloaded while the
 * package is made, the archive in ranges over as many batches as it takes,
 * and verified before it goes in: the manifest's signature and version
 * (`manifest()`), and the archive's size and SHA-256 (`verify()`).
 */
final readonly class PackageRelease
{
    /** The release's signed manifest, as the feed serves it. */
    public const string MANIFEST = 'release/manifest.json';

    /** The release's archive. */
    public const string ARCHIVE = 'release/croon.zip';

    public function __construct(
        private HttpClient $http,
        private ReleaseSignature $signature,
        private string $feedUrl,
        private ?int $contract,
        private string $installed,
    ) {}

    /**
     * The release to carry, as the feed names it.
     *
     * @return array{version: string, manifestUrl: string, archiveUrl: string}
     *
     * @throws OperationConflict `release_unavailable` when the feed cannot be read or offers none as new as this installation
     */
    public function choose(): array
    {
        try {
            $release = (new ReleaseFeed($this->http))->read($this->feedUrl)->offered($this->contract);
        } catch (UpdateFailed) {
            $release = null;
        }

        if ($release === null || version_compare($release->version, $this->installed, '<')) {
            throw new OperationConflict('release_unavailable');
        }

        return ['version' => $release->version, 'manifestUrl' => $release->manifestUrl, 'archiveUrl' => $release->archiveUrl];
    }

    /**
     * Downloads the signed manifest of the release `choose()` named into
     * `$envelopePath`, verified, and returns the archive's size and SHA-256
     * it signs.
     *
     * @param  array{version: string, manifestUrl: string, archiveUrl: string}  $release
     * @return array{bytes: int, sha256: string}
     *
     * @throws BackupFailed `release_unavailable` when it cannot be downloaded or does not verify; `write_failed`
     */
    public function manifest(array $release, string $envelopePath): array
    {
        try {
            $response = $this->http->get($release['manifestUrl'], ReleaseSignature::MAX_BYTES);
            $manifest = $response->isOk() ? $this->signature->verify($response->body) : null;
        } catch (UpdateFailed $exception) {
            throw new BackupFailed('release_unavailable', 'The release manifest could not be downloaded.', $exception);
        }

        if ($manifest === null || $manifest->version !== $release['version']) {
            throw new BackupFailed('release_unavailable', 'The release manifest could not be read or does not match the feed.');
        }

        if (@file_put_contents($envelopePath, $response->body) === false) {
            throw new BackupFailed('write_failed', 'Could not write the release manifest.');
        }

        return ['bytes' => $manifest->archiveBytes, 'sha256' => $manifest->archiveSha256];
    }

    /**
     * Downloads the archive from byte `$bytes` on, in ranges within
     * `$limits` as the updater does (`RangedDownload`), so a slow link
     * resumes in the next batch, and returns how many bytes are there now.
     *
     * @throws BackupFailed `release_unavailable`, `write_failed`
     */
    public function download(string $archiveUrl, string $archivePath, int $bytes, int $total, BatchLimits $limits): int
    {
        try {
            return (new RangedDownload($this->http, ReleaseInstaller::CHUNK_BYTES))->advance($archiveUrl, $archivePath, $bytes, $total, $limits);
        } catch (UpdateFailed $exception) {
            throw new BackupFailed($exception->reason === 'write_failed' ? 'write_failed' : 'release_unavailable', 'The release could not be downloaded.', $exception);
        }
    }

    /**
     * Checks the downloaded archive against the size and SHA-256 its signed
     * manifest gives.
     *
     * @throws BackupFailed `release_unavailable` when it does not match
     */
    public static function verify(string $archivePath, int $bytes, string $sha256): void
    {
        clearstatcache(true, $archivePath);

        if (! is_file($archivePath) || filesize($archivePath) !== $bytes || ! hash_equals($sha256, (string) hash_file('sha256', $archivePath))) {
            throw new BackupFailed('release_unavailable', 'The downloaded release does not match its signed manifest.');
        }
    }
}
