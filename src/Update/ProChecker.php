<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Extension\Contract;
use Croon\License\LicenseFailed;
use Croon\License\LicenseService;
use Croon\License\ProLicense;
use DateTimeImmutable;

/**
 * Asks the license service which Croon Pro release the kept key offers
 * for this Croon's contract, and keeps the outcome for a day in
 * `storage/pro-update/check.json`, as the check for Croon's releases does.
 * The release's manifest is fetched and verified before anything it says
 * is shown. Without a kept key there is nothing to ask: `no_license`. Before
 * an update to another contract, it also asks what the key offers for that
 * one (`offer()`).
 */
final readonly class ProChecker
{
    private const string FILE = 'check.json';

    public function __construct(
        private HttpClient $http,
        private ReleaseSignature $signature,
        private UpdateStore $store,
        private LicenseService $service,
        private ProLicense $license,
        private string $croonVersion,
    ) {}

    /**
     * Asks for the release now.
     *
     * @throws UpdateFailed `write_failed` when the outcome cannot be kept
     */
    public function check(DateTimeImmutable $now): ProCheck
    {
        $contract = Contract::of($this->croonVersion);

        try {
            $check = $this->ask($contract, $now);
        } catch (UpdateFailed|LicenseFailed $failure) {
            $check = new ProCheck($now, $contract, error: $failure->reason);
        }

        $this->store->writeJson(self::FILE, $check->toArray());

        return $check;
    }

    /**
     * Forgets the last check, which was for the key kept then.
     */
    public function forget(): void
    {
        $this->store->delete(self::FILE);
    }

    /**
     * Asks now, without keeping the outcome, which Pro release the key
     * offers for `$contract`, another than this Croon's.
     */
    public function offer(int $contract, DateTimeImmutable $now): ProOffer
    {
        try {
            $manifest = $this->ask($contract, $now)->manifest;
        } catch (UpdateFailed|LicenseFailed $failure) {
            return new ProOffer(null, $failure->reason);
        }

        return $manifest === null ? new ProOffer(null, 'no_release') : new ProOffer($manifest->version);
    }

    /**
     * The last check, if it ran within a day and for this Croon's contract,
     * while a key is kept: one made before an update to another contract
     * offers a Pro that would not load.
     */
    public function last(DateTimeImmutable $now): ?ProCheck
    {
        $data = $this->store->readJson(self::FILE);
        $check = $data === null ? null : ProCheck::fromArray($data, $this->signature);

        return $check !== null && $this->license->current() !== null && $check->contract === Contract::of($this->croonVersion) && $now->getTimestamp() - $check->checkedAt->getTimestamp() < UpdateChecker::KEEP_SECONDS ? $check : null;
    }

    /**
     * @throws UpdateFailed
     * @throws LicenseFailed
     */
    private function ask(int $contract, DateTimeImmutable $now): ProCheck
    {
        $license = $this->license->current() ?? throw new UpdateFailed('no_license', 'No Croon Pro key is kept.');
        $release = $this->service->proRelease($license->key, $contract);

        if ($release === null) {
            return new ProCheck($now, $contract);
        }

        $response = $this->http->get($release->manifestUrl, ReleaseSignature::MAX_BYTES);

        if (! $response->isOk()) {
            throw new UpdateFailed('feed_unavailable', sprintf('The Pro manifest answered HTTP %d.', $response->status));
        }

        $manifest = $this->signature->verify($response->body, ReleaseManifest::PRO_PRODUCT);

        if ($manifest->version !== $release->version || $manifest->contract !== $contract) {
            throw new UpdateFailed('version_mismatch', 'The license service and the signed manifest name different releases.');
        }

        return new ProCheck($now, $contract, $release, $response->body, $manifest);
    }
}
