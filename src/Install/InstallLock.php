<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Paths;
use Croon\Validation\ValidationFailed;

/**
 * `storage/install.lock`, held by every request that installs or restores
 * a package into the installation, so two never run at once: a second one
 * is refused at once rather than queued. The file stays in place, because
 * deleting a lock file lets a waiting request lock a stale copy while
 * another locks a new one.
 */
final readonly class InstallLock
{
    /**
     * @param  resource  $handle
     */
    private function __construct(private mixed $handle) {}

    /**
     * @throws InstallationInProgress when another request holds it
     * @throws ValidationFailed `requirements` → `not_met` when `storage/` is not writable
     */
    public static function acquire(Paths $paths): self
    {
        $handle = is_writable($paths->storage()) ? fopen($paths->storage('install.lock'), 'c') : false;

        if ($handle === false) {
            throw new ValidationFailed(['requirements' => 'not_met']);
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new InstallationInProgress('Another installation is running.');
        }

        return new self($handle);
    }

    public function release(): void
    {
        fclose($this->handle);
    }
}
