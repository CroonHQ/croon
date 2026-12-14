<?php

declare(strict_types=1);

namespace Croon\Update;

use DateTimeImmutable;

/**
 * Checks the release feed for a newer release when someone asks (Settings ›
 * Updates), or when someone who manages the project opens the panel and
 * no check ran in the last day, and keeps the outcome for a day so the
 * page shows it again without asking the feed. The check fetches the feed and the
 * latest release's manifest, and sends them nothing about the
 * installation; the manifest is verified before anything it says is
 * shown. While Pro is loaded (`$proContract`), the release offered is the
 * latest of the major version Pro was made for, and a newer major is
 * named (`heldBack`), since installing it leaves Pro unloaded; it is
 * checked too (`next`), with the Pro release the kept key offers for it,
 * which installing it needs: only then, the key and that contract are sent,
 * to the license service.
 */
final readonly class UpdateChecker
{
    public const int KEEP_SECONDS = 86_400;

    private const string FILE = 'check.json';

    public function __construct(
        private HttpClient $http,
        private ReleaseSignature $signature,
        private UpdateStore $store,
        private string $feedUrl,
        private ProChecker $pro,
        private ?int $proContract = null,
    ) {}

    /**
     * Asks the feed for its latest release now.
     *
     * @throws UpdateFailed `write_failed` when the outcome cannot be kept
     */
    public function check(DateTimeImmutable $now): UpdateCheck
    {
        try {
            $feed = (new ReleaseFeed($this->http))->read($this->feedUrl);
            $release = $feed->offered($this->proContract);
            $heldBack = $feed->heldBack($this->proContract);
            $next = $heldBack === null ? null : $this->next($heldBack, $now);

            if ($release === null) {
                $check = new UpdateCheck($now, heldBack: $heldBack?->version, proContract: $this->proContract, next: $next);
            } else {
                [$envelope, $manifest] = $this->manifest($release);
                $check = new UpdateCheck($now, $release, $envelope, $manifest, heldBack: $heldBack?->version, proContract: $this->proContract, next: $next);
            }
        } catch (UpdateFailed $exception) {
            $check = new UpdateCheck($now, error: $exception->reason, proContract: $this->proContract);
        }

        $this->store->writeJson(self::FILE, $check->toArray());

        return $check;
    }

    /**
     * The last check, if it ran within a day and with the Pro loaded now:
     * one made before Pro was installed or updated may offer what it no
     * longer accepts.
     */
    public function last(DateTimeImmutable $now): ?UpdateCheck
    {
        $data = $this->store->readJson(self::FILE);
        $check = $data === null ? null : UpdateCheck::fromArray($data, $this->signature);

        return $check !== null && $check->proContract === $this->proContract && $now->getTimestamp() - $check->checkedAt->getTimestamp() < self::KEEP_SECONDS ? $check : null;
    }

    /**
     * The outcome for the newer major Pro holds back. A manifest that cannot
     * be read is its own error: what this major offers stays offered.
     */
    private function next(FeedRelease $release, DateTimeImmutable $now): UpdateCheck
    {
        try {
            [$envelope, $manifest] = $this->manifest($release);
        } catch (UpdateFailed $exception) {
            return new UpdateCheck($now, error: $exception->reason, proContract: $this->proContract);
        }

        return new UpdateCheck($now, $release, $envelope, $manifest, proContract: $this->proContract, pro: $this->pro->offer($manifest->contract, $now));
    }

    /**
     * The signed manifest of a release the feed names, verified, with its text.
     *
     * @return array{string, ReleaseManifest}
     *
     * @throws UpdateFailed
     */
    private function manifest(FeedRelease $release): array
    {
        $response = $this->http->get($release->manifestUrl, ReleaseSignature::MAX_BYTES);

        if (! $response->isOk()) {
            throw new UpdateFailed('feed_unavailable', sprintf('The manifest answered HTTP %d.', $response->status));
        }

        $manifest = $this->signature->verify($response->body);

        if ($manifest->version !== $release->version) {
            throw new UpdateFailed('version_mismatch', 'The feed and the signed manifest name different versions.');
        }

        return [$response->body, $manifest];
    }
}
