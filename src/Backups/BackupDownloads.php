<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Auth\Actor;
use Croon\Operations\OperationLog;
use Croon\Operations\Outcome;
use DateTimeImmutable;

/**
 * Hands out finished backups for download and logs each download as
 * `backups.download`, so the operation log shows who took a copy of the
 * project's data. Who may download is the controller's to check: people
 * signed in to the panel with the project permission.
 */
final readonly class BackupDownloads
{
    public function __construct(
        private BackupStore $store,
        private OperationLog $log,
    ) {}

    /**
     * The path of backup `$file`, or null when there is none; `$logged`
     * records the download (not for a request that resumes one).
     */
    public function open(Actor $actor, string $file, bool $logged, DateTimeImmutable $now): ?string
    {
        if ($this->store->find($file) === null) {
            return null;
        }

        if ($logged) {
            $this->log->record('backups.download', $actor, Outcome::Succeeded, ['file' => $file], 0, $now);
        }

        return $this->store->path($file);
    }
}
