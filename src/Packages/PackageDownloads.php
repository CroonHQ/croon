<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Auth\Actor;
use Croon\Operations\OperationLog;
use Croon\Operations\Outcome;
use DateTimeImmutable;

/**
 * Hands out packages for download and logs each download as
 * `packages.download`, so the operation log shows who took a copy of the
 * project, as for backups. Who may download is the controller's to check.
 */
final readonly class PackageDownloads
{
    public function __construct(
        private PackageStore $store,
        private OperationLog $log,
    ) {}

    /**
     * The path of package `$file`, or null when there is none; `$logged`
     * records the download (not for a request that resumes one).
     */
    public function open(Actor $actor, string $file, bool $logged, DateTimeImmutable $now): ?string
    {
        if ($this->store->find($file) === null) {
            return null;
        }

        if ($logged) {
            $this->log->record('packages.download', $actor, Outcome::Succeeded, ['file' => $file], 0, $now);
        }

        return $this->store->path($file);
    }
}
