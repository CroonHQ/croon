<?php

declare(strict_types=1);

namespace Croon\License;

use DateTimeImmutable;

/**
 * The installation's Pro key: entered in the panel, activated with the
 * license service, and kept with its token in `storage/license.json`.
 * The token is renewed on the daily check for updates, and whenever
 * someone checks for updates or for Pro, so a domain added in the account
 * or a cancelled key takes effect then; only activating the key adds the
 * host it runs at. A service that does not answer never removes an
 * activation: the last token stays until it answers again. A key the
 * service refuses keeps its place, without a token, so the panel can say
 * why.
 */
final readonly class ProLicense
{
    public function __construct(
        private LicenseService $service,
        private LicenseFile $file,
    ) {}

    public function current(): ?License
    {
        return $this->file->read();
    }

    /**
     * Activates `$key` for `$host` (the one the panel was opened at, null
     * outside a web request) and keeps it, replacing any key kept before.
     * A refused or unanswered key keeps nothing.
     *
     * @throws LicenseFailed
     */
    public function activate(string $key, ?string $host, DateTimeImmutable $now): License
    {
        $grant = $this->service->activate($key, $host);
        $license = new License($key, $grant->token, $grant->domains, $now);
        $this->file->write($license);

        return $license;
    }

    /**
     * Asks the service for a fresh token for the kept key's domains as
     * they are (a renewal never adds the host it runs at), and keeps the
     * answer: a new token, the token dropped when the key is refused, or
     * the last token with the reason the service could not be reached.
     * A key removed or replaced while the service took to answer stays as
     * it was left. Null without a kept key.
     */
    public function refresh(DateTimeImmutable $now): ?License
    {
        $current = $this->file->read();

        if ($current === null) {
            return null;
        }

        try {
            $grant = $this->service->renew($current->key);
            $license = new License($current->key, $grant->token, $grant->domains, $now);
        } catch (LicenseFailed $failure) {
            if (! $failure->refused && $current->token === null && $current->error !== null) {
                // The refusal stays what the panel explains.
                return $current;
            }

            $license = $failure->refused
                ? new License($current->key, null, [], $now, $failure->reason)
                : new License($current->key, $current->token, $current->domains, $current->checkedAt, $failure->reason);
        }

        $kept = $this->file->read();

        if ($kept?->key !== $current->key) {
            return $kept;
        }

        try {
            $this->file->write($license);
        } catch (LicenseFailed) {
            return $current;
        }

        return $license;
    }

    public function remove(): void
    {
        $this->file->delete();
    }
}
